package be.webweaver.apps.caskandlabel.data

import android.util.Log
import be.webweaver.apps.caskandlabel.BuildConfig
import be.webweaver.apps.caskandlabel.core.SyncMerge
import be.webweaver.apps.caskandlabel.core.SyncOutcome
import be.webweaver.apps.caskandlabel.core.SyncQueue
import be.webweaver.apps.caskandlabel.core.SyncQueue.Kind
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.launch
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.booleanOrNull
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import java.io.IOException
import java.time.Instant

/**
 * One sync round (docs/spec/03-sync.md): first **up** (the queue, in its order: deletions, bottles, tastings), then
 * **down** (restore once, my changes from other devices, the group snapshots, missing photo files). At most one
 * round at a time. A round runs when the app opens or comes to the front, when the network comes back, after each
 * change, and from [SyncJob] in the background while something still waits.
 */
object Sync {
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    private val lock = Mutex()

    /** [stillWaiting]: changes still in the queue; [failure]: why the round stopped (null = it ran through). */
    data class Result(val stillWaiting: Boolean, val failure: Throwable? = null)

    private val _running = MutableStateFlow(false)
    val running: StateFlow<Boolean> = _running.asStateFlow()

    /** Bumped when photo files arrive, so rows pick the file on the phone instead of the link. */
    internal val photos = MutableStateFlow(0)

    /** Sends what waits, without waiting for it (after each change). */
    fun kick() {
        scope.launch { runCatching { round(pull = false) } }
    }

    suspend fun round(pull: Boolean, fromJob: Boolean = false): Result = lock.withLock {
        val store = Repository.storeOrNull() ?: return Result(stillWaiting = false)
        _running.value = true
        try {
            var failure = push(store)
            if (failure == null && pull) {
                failure = try {
                    down(store)
                    null
                } catch (e: CancellationException) {
                    throw e
                } catch (e: Exception) {
                    e
                }
            }
            if (failure != null && BuildConfig.DEBUG) Log.i("CaskAndLabel", "sync stopped: $failure")
            val waiting = Repository.storeOrNull()?.data?.value?.queue?.pending?.isNotEmpty() == true
            // The job retries with backoff by itself; from the app, hand what still waits to the job.
            if (waiting && !fromJob) Repository.appContextOrNull?.let { SyncJob.schedule(it) }
            Result(waiting, failure)
        } finally {
            _running.value = false
        }
    }

    // Up

    /** Sends the queue in order. Returns why it stopped, or null when every item was sent or parked. */
    private suspend fun push(store: LocalStore): Throwable? {
        for (item in store.data.value.queue.ordered) {
            if (!Repository.hasSession) return ApiException(401, "invalid_token", "signed out")
            val failure: Exception? = try {
                send(store, item)
                null
            } catch (e: ApiException) {
                e
            } catch (e: IOException) {
                e
            }
            when (if (failure == null) SyncOutcome.DONE else SyncOutcome.of((failure as? ApiException)?.status)) {
                SyncOutcome.DONE -> store.update { it.copy(queue = it.queue.complete(item)) }
                SyncOutcome.REFUSED -> store.update {
                    it.copy(queue = it.queue.reject(item, failure?.message.orEmpty(), Repository.now()))
                }
                SyncOutcome.STOP -> return failure
            }
        }
        return null
    }

    private suspend fun send(store: LocalStore, item: SyncQueue.Item) {
        val api = Repository.api
        val json = api.json
        val id = item.id
        when (item.kind) {
            Kind.deleteTasting -> api.send("DELETE", "tastings/$id")
            Kind.deleteBottle -> api.send("DELETE", "bottles/$id")
            Kind.leaveBottle -> api.send("DELETE", "bottles/$id/holders/me")
            Kind.tasting -> {
                // The latest state on the phone; gone from the phone means nothing left to send.
                val t = store.data.value.tastings[id] ?: return
                val body = TastingPut(
                    bottleId = t.bottleId, groupId = t.groupId, scoreHalfSteps = t.scoreHalfSteps, nose = t.nose,
                    palate = t.palate, finish = t.finish, flavorWords = t.flavorWords, pricePaidEur = t.pricePaidEur,
                    tastedAt = t.tastedAt, editedAt = t.editedAt ?: Repository.now(),
                )
                val answer = json.decodeFromString(TastingPutAnswer.serializer(),
                    api.send("PUT", "tastings/$id", json.encodeToString(TastingPut.serializer(), body)).body)
                // The server's copy (newer when `stale`), unless the phone changed it meanwhile.
                store.update { d -> if (d.tastings[id] == t) d.copy(tastings = d.tastings + (id to answer.tasting)) else d }
            }
            Kind.bottle -> {
                val b = store.data.value.bottles[id] ?: return
                val me = store.userId
                if (b.createdBy?.userId != null && b.createdBy.userId != me) {
                    // A group mate's bottle: only "on my list" is mine to write (R-BOT-3).
                    api.send("PUT", "bottles/$id/holders/me")
                    return
                }
                val answer = json.decodeFromString(BottlePutAnswer.serializer(),
                    api.send("PUT", "bottles/$id", json.encodeToString(BottlePut.serializer(), b.toPut(me))).body)
                // Only the files the server doesn't have yet (a photo is sent once). Interrupted: the next round asks again.
                for (what in answer.upload) {
                    val sha = if (what == "label") b.labelPhoto?.sha256 else b.photos.firstOrNull { it.id == what }?.sha256
                    val file = sha?.let { Repository.photoFile(it) }?.takeIf { it.exists() } ?: continue
                    api.putJpeg(if (what == "label") "bottles/$id/label/file" else "bottles/$id/photos/$what/file", file.readBytes())
                }
                store.update { d -> if (d.bottles[id] == b) d.copy(bottles = d.bottles + (id to answer.bottle)) else d }
            }
        }
    }

    private fun Bottle.toPut(me: String) = BottlePut(
        name = name, brand = brand, distillery = distillery, kind = kind, country = country, region = region,
        ageYears = ageYears, vintage = vintage, abv = abv, volumeCl = volumeCl, caskTypes = caskTypes,
        caskDetails = caskDetails, features = features, peated = peated, flavorProfile = flavorProfile,
        flavorWords = flavorWords, description = description, barcode = barcode, labelText = labelText, place = place,
        founded = founded, owner = owner, website = website, articleUrl = articleUrl, sources = sources,
        visibility = visibility,
        // The holders I set; those someone else added stay on the server.
        holders = holders.filter { it.addedBy == me }.map { it.userId },
        labelPhoto = labelPhoto?.let { Sha(it.sha256) },
        photos = photos.map { PhotoPut(it.id, it.kind, it.text, it.sha256) },
        editedAt = editedAt ?: Repository.now(),
    )

    // Down

    private suspend fun down(store: LocalStore) {
        if (!store.data.value.restored) restore(store)
        changes(store)
        groups(store)
        photoFiles(store)
    }

    /** `GET /me/data`, all pages: only adds what the phone doesn't have; the phone wins (§6). */
    private suspend fun restore(store: LocalStore) {
        val api = Repository.api
        val json = api.json
        val bottles = mutableListOf<Bottle>()
        val tastings = mutableListOf<Tasting>()
        var cursor: String? = null
        do {
            val page = json.parseToJsonElement(api.get("me/data", mapOf("limit" to "500", "cursor" to cursor)).body).jsonObject
            for (item in page["items"]?.jsonArray.orEmpty()) {
                when (item.jsonObject["type"]?.jsonPrimitive?.content) {
                    "bottle" -> bottles += json.decodeFromJsonElement(Bottle.serializer(), item)
                    "tasting" -> tastings += json.decodeFromJsonElement(Tasting.serializer(), item)
                }
            }
            cursor = (page["nextCursor"] as? JsonPrimitive)?.takeIf { it.isString }?.content
        } while (cursor != null)
        store.update { d ->
            d.copy(
                bottles = bottles.filter { it.id !in d.bottles && !d.queue.waitsFor(it.id) }.associateBy { it.id } + d.bottles,
                tastings = tastings.filter { it.id !in d.tastings && !d.queue.waitsFor(it.id) }.associateBy { it.id } + d.tastings,
                restored = true,
            )
        }
    }

    /** `GET /me/changes` from the kept cursor until `more` is false; a too old cursor means a restore (§6). */
    private suspend fun changes(store: LocalStore) {
        val api = Repository.api
        val json = api.json
        var reset = false
        while (true) {
            val body = try {
                api.get("me/changes", mapOf("since" to store.data.value.changesCursor)).body
            } catch (e: ApiException) {
                if (e.status != 410 || reset) throw e
                reset = true
                store.update { it.copy(changesCursor = null, restored = false) }
                restore(store)
                continue
            }
            val page = json.parseToJsonElement(body).jsonObject
            val items = page["items"]?.jsonArray.orEmpty().map { it.jsonObject }
            val cursor = page["cursor"]?.jsonPrimitive?.content
            store.update { d -> items.fold(d) { acc, item -> apply(acc, item) }.copy(changesCursor = cursor ?: d.changesCursor) }
            if (page["more"]?.jsonPrimitive?.booleanOrNull != true) break
        }
    }

    /** One row of my changes: the newest edit wins, except while a change of it waits; a delete is final. */
    private fun apply(d: AccountData, item: JsonObject): AccountData {
        val json = Repository.api.json
        val type = item["type"]?.jsonPrimitive?.content
        val id = item["id"]?.jsonPrimitive?.content ?: return d
        if (item["deleted"]?.jsonPrimitive?.booleanOrNull == true) {
            return when (type) {
                "bottle" -> d.copy(bottles = d.bottles - id)
                "tasting" -> d.copy(tastings = d.tastings - id)
                else -> d
            }
        }
        val waiting = d.queue.waitsFor(id)
        return when (type) {
            "bottle" -> {
                val b = json.decodeFromJsonElement(Bottle.serializer(), item)
                val mine = d.bottles[id]
                if (SyncMerge.serverWins(mine?.editedAt, b.editedAt, mine != null, waiting)) d.copy(bottles = d.bottles + (id to b)) else d
            }
            "tasting" -> {
                val t = json.decodeFromJsonElement(Tasting.serializer(), item)
                val mine = d.tastings[id]
                if (SyncMerge.serverWins(mine?.editedAt, t.editedAt, mine != null, waiting)) d.copy(tastings = d.tastings + (id to t)) else d
            }
            else -> d
        }
    }

    /**
     * My groups and a snapshot of each, asked with its ETag (unchanged → `304`, nothing to read). A group that's no
     * longer in the list goes from the phone, with its snapshot; my own data stays (§5).
     */
    private suspend fun groups(store: LocalStore) {
        val api = Repository.api
        val list = Repository.fetchGroups()
        val before = store.groups.value.snapshots
        val kept = mutableMapOf<String, KeptSnapshot>()
        val hourAgo = Instant.now().minusSeconds(50 * 60)
        for (g in list) {
            val old = before[g.id]
            // Signed photo links last an hour: an older copy whose photos aren't all on the phone is asked in full.
            val linksOk = old != null && (Instant.parse(old.fetchedAt).isAfter(hourAgo) ||
                old.snapshot.bottles.all { b -> b.labelPhoto == null || Repository.photoFile(b.labelPhoto.sha256).exists() })
            if (old != null && linksOk && old.etag != null && old.etag == g.etag) {
                kept[g.id] = old
                continue
            }
            try {
                val response = api.get("groups/${g.id}/snapshot", ifNoneMatch = old?.etag?.takeIf { linksOk })
                kept[g.id] = if (response.status == 304 && old != null) old
                else KeptSnapshot(api.json.decodeFromString(Snapshot.serializer(), response.body), response.etag, Repository.now())
            } catch (e: ApiException) {
                // Left or removed between the two calls: the group goes with the next list.
                if (e.status != 403 && e.status != 404) throw e
            }
        }
        store.updateGroups { GroupsData(list, kept) }
    }

    /** Label photos not on the phone yet, through their signed links; at most 30 per round (§9). */
    private suspend fun photoFiles(store: LocalStore) {
        val api = Repository.api
        val own = store.data.value.bottles.values
        val bottles = (own + store.groups.value.snapshots.values.flatMap { it.snapshot.bottles }).distinctBy { it.id }
        var fetched = 0
        for (b in bottles) {
            val photo = b.labelPhoto ?: continue
            if (Repository.photoFile(photo.sha256).exists()) continue
            if (fetched >= 30) break
            var url = photo.url ?: continue
            fetched++
            val bytes = try {
                api.download(url)
            } catch (e: ApiException) {
                // An expired link: my own bottle can be asked again at once; a group's comes with its next snapshot.
                if (e.status != 403 || b.id !in store.data.value.bottles) continue
                url = freshLink(b.id) ?: continue
                runCatching { api.download(url) }.getOrNull() ?: continue
            }
            if (Api.sha256(bytes) == photo.sha256) Repository.keepPhoto(bytes)
        }
        if (fetched > 0) photos.value++
    }

    /** A bottle from the server (not the phone), for a fresh photo link. */
    private suspend fun freshLink(id: String): String? = runCatching {
        val api = Repository.api
        val bottle = api.json.parseToJsonElement(api.get("bottles/$id").body).jsonObject["bottle"] ?: return null
        api.json.decodeFromJsonElement(Bottle.serializer(), bottle).labelPhoto?.url
    }.getOrNull()
}
