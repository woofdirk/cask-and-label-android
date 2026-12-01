package be.webweaver.apps.caskandlabel.data

import android.content.Context
import be.webweaver.apps.caskandlabel.core.SyncQueue
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.flatMapLatest
import kotlinx.coroutines.flow.flowOf
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.withTimeoutOrNull
import kotlinx.serialization.builtins.ListSerializer
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.put
import java.io.File
import java.io.IOException
import java.time.Instant
import java.time.temporal.ChronoUnit
import java.util.UUID

/**
 * The app's data, offline-first (docs/spec/03-sync.md): the screens read the phone's working copy ([LocalStore]);
 * my changes go into it and into the queue, and [Sync] sends them and brings down what changed. Only the calls of
 * §1.5 (sign-in, groups, invites, profile) go straight to the server and need a connection.
 */
object Repository {
    private lateinit var appContext: Context
    private lateinit var session: SessionStore
    internal lateinit var api: Api
        private set

    private val _signedIn = MutableStateFlow(false)

    /** True while there is a session token; false after signing out or when the server ended the session. */
    val signedIn: StateFlow<Boolean> = _signedIn.asStateFlow()

    @Volatile private var token: String? = null

    private val _store = MutableStateFlow<LocalStore?>(null)

    /** The signed-in account's working copy (null until its id is known). */
    val store: StateFlow<LocalStore?> = _store.asStateFlow()

    val hasSession: Boolean get() = token != null
    val currentUserId: String? get() = _store.value?.userId
    val currentEmail: String? get() = _store.value?.data?.value?.me?.user?.email

    private val accountsDir get() = File(appContext.filesDir, "accounts")
    private val photosDir get() = File(appContext.filesDir, "photos").apply { mkdirs() }

    fun init(context: Context) {
        if (::api.isInitialized) return
        appContext = context.applicationContext
        session = SessionStore(appContext)
        api = Api(tokens = { token }, onSignedOut = { forget() })
        token = session.read()
        if (token != null) session.userId()?.let { open(it) }
        _signedIn.value = token != null
    }

    internal val appContextOrNull: Context? get() = if (::appContext.isInitialized) appContext else null

    private val json get() = api.json

    private fun open(userId: String) {
        if (_store.value?.userId == userId) return
        session.writeUserId(userId)
        _store.value = LocalStore(userId, accountsDir, json)
    }

    internal fun storeOrNull(): LocalStore? = _store.value?.takeIf { token != null }

    private fun requireStore(): LocalStore = _store.value ?: error("not signed in")

    // Account (docs/spec/02-api.md §2–3): online only

    /** Makes the account and signs in; a confirmation code is on its way by mail. */
    suspend fun signUp(email: String, password: String) = startSession("auth/register", email, password)

    suspend fun signIn(email: String, password: String) = startSession("auth/login", email, password)

    private suspend fun startSession(path: String, email: String, password: String) {
        val body = buildJsonObject {
            put("email", email)
            put("password", password)
            put("deviceName", android.os.Build.MODEL)
        }
        val answer = json.decodeFromString(SessionAnswer.serializer(), api.send("POST", path, body.toString()).body)
        token = answer.token
        session.write(answer.token)
        // The same account again: its working copy and waiting changes are still here and go on.
        open(answer.user.id)
        requireStore().update { it.copy(me = it.me?.copy(user = answer.user) ?: Me(answer.user)) }
        _signedIn.value = true
    }

    /** The code from the confirmation mail. */
    suspend fun verify(code: String) {
        api.send("POST", "auth/verify", buildJsonObject { put("code", code.trim()) }.toString())
    }

    suspend fun resendCode() {
        api.send("POST", "auth/verify/send")
    }

    /** Sends what waits (if it can, briefly), then ends the session. The account's data stays on the phone. */
    suspend fun signOut() {
        withTimeoutOrNull(10_000) { runCatching { Sync.round(pull = false) } }
        runCatching { api.send("POST", "auth/logout") }
        forget()
    }

    private fun forget() {
        token = null
        _store.value = null
        session.clear()
        _signedIn.value = false
    }

    /** The account, its profile (null until made) and Premium, from the server; kept for opening offline. */
    suspend fun me(): Me {
        val me = json.decodeFromString(Me.serializer(), api.get("me").body)
        open(me.user.id)
        requireStore().update { it.copy(me = me) }
        return me
    }

    /** The last `me` kept on the phone. */
    fun cachedMe(): Me? = _store.value?.data?.value?.me

    /** The profile holds the display name group mates see and when you confirmed being 18+. */
    suspend fun createProfile(displayName: String) {
        putProfile(buildJsonObject {
            put("displayName", displayName)
            put("adultConfirmedAt", now())
        })
    }

    suspend fun renameProfile(displayName: String) {
        putProfile(buildJsonObject { put("displayName", displayName) })
    }

    private suspend fun putProfile(body: JsonObject) {
        api.send("PUT", "me/profile", body.toString())
    }

    // Groups (§4): changes online only; the list and snapshots are kept

    /** My groups, as last fetched. */
    @OptIn(ExperimentalCoroutinesApi::class)
    val groups: Flow<List<GroupSummary>> = _store.flatMapLatest { s -> s?.groups?.map { it.groups } ?: flowOf(emptyList()) }

    internal suspend fun fetchGroups(): List<GroupSummary> {
        val items = json.parseToJsonElement(api.get("groups").body).jsonObject["items"] ?: JsonArray(emptyList())
        return json.decodeFromJsonElement(ListSerializer(GroupSummary.serializer()), items).sortedBy { it.name.lowercase() }
    }

    suspend fun createGroup(name: String) {
        api.send("POST", "groups", buildJsonObject { put("name", name) }.toString())
    }

    suspend fun createInvite(groupId: String): String {
        val invite = json.parseToJsonElement(api.send("POST", "groups/$groupId/invites").body).jsonObject["invite"]!!
        return json.decodeFromJsonElement(Invite.serializer(), invite).code
    }

    /** Admins revoke a code: it stops working for anyone who has not joined yet. */
    suspend fun revokeInvite(groupId: String, code: String) {
        val items = json.parseToJsonElement(api.get("groups/$groupId/invites").body).jsonObject["items"] ?: return
        val invite = json.decodeFromJsonElement(ListSerializer(Invite.serializer()), items).firstOrNull { it.code == code } ?: return
        api.send("DELETE", "groups/$groupId/invites/${invite.id}")
    }

    suspend fun joinWithCode(code: String) {
        api.send("POST", "invites/accept", buildJsonObject { put("code", code) }.toString())
    }

    /** My tastings in the group become private again (same choice as the iOS app), also on the phone. */
    suspend fun leaveGroup(groupId: String) {
        api.send("POST", "groups/$groupId/leave", buildJsonObject { put("keepAsPrivate", true) }.toString())
        val store = requireStore()
        store.updateGroups { g -> GroupsData(g.groups.filterNot { it.id == groupId }, g.snapshots - groupId) }
        store.update { d -> d.copy(tastings = d.tastings.mapValues { (_, t) -> if (t.groupId == groupId) t.copy(groupId = null) else t }) }
    }

    // What I may see, from the phone

    /** Everything I may see: my own tastings (from the phone) and those my groups share (their snapshots). */
    @OptIn(ExperimentalCoroutinesApi::class)
    val tastings: Flow<List<TastingRow>> = _store.flatMapLatest { s ->
        s?.let { combine(it.data, it.groups, Sync.photos) { d, g, _ -> rows(it.userId, d, g) } } ?: flowOf(emptyList())
    }

    private fun rows(userId: String, d: AccountData, g: GroupsData): List<TastingRow> {
        val snapshots = g.groups.mapNotNull { g.snapshots[it.id]?.snapshot }
        val bottles = snapshots.flatMap { it.bottles }.associateBy { it.id } + d.bottles
        val groupNames = g.groups.associate { it.id to it.name }
        val myName = d.me?.profile?.displayName
        val rows = LinkedHashMap<String, TastingRow>()
        // Mine only from the phone: a tasting deleted here (still waiting to go up) must not come back from a snapshot.
        for (t in snapshots.flatMap { it.tastings }.filter { it.userId != userId }) {
            rows[t.id] = t.toRow(bottles[t.bottleId], t.displayName, groupNames[t.groupId])
        }
        for (t in d.tastings.values) rows[t.id] = t.toRow(bottles[t.bottleId], myName, groupNames[t.groupId])
        return rows.values.sortedByDescending { it.tastedAt }
    }

    private fun Tasting.toRow(bottle: Bottle?, name: String?, groupName: String?) = TastingRow(
        id = id, bottleId = bottleId, userId = userId, groupId = groupId, scoreHalfSteps = scoreHalfSteps,
        nose = nose, palate = palate, finish = finish, flavorWords = flavorWords, pricePaidEur = pricePaidEur,
        tastedAt = tastedAt, bottle = bottle, displayName = name, groupName = groupName, labelPhoto = labelPhoto(bottle),
    )

    /** A bottle I may see: from the phone, else from the server (null offline or when it's not readable). */
    suspend fun bottle(id: String): Bottle? {
        localBottles()[id]?.let { return it }
        return try {
            json.decodeFromJsonElement(Bottle.serializer(), json.parseToJsonElement(api.get("bottles/$id").body).jsonObject["bottle"]!!)
        } catch (e: ApiException) {
            if (e.status == 404) null else throw e
        } catch (_: IOException) {
            null
        }
    }

    private fun localBottles(): Map<String, Bottle> {
        val s = _store.value ?: return emptyMap()
        val g = s.groups.value
        return g.groups.mapNotNull { g.snapshots[it.id]?.snapshot }.flatMap { it.bottles }.associateBy { it.id } + s.data.value.bottles
    }

    /**
     * Bottles I may see whose name, brand or distillery matches: those on the phone (mine and my groups'), and with
     * a connection also others' (`GET /bottles?q=`, at least 2 characters). Without a query: those on the phone.
     */
    suspend fun searchBottles(query: String): List<Bottle> {
        val q = query.trim()
        val here = localBottles().values.filter {
            q.isEmpty() || listOfNotNull(it.name, it.brand, it.distillery).any { field -> field.contains(q, ignoreCase = true) }
        }
        val others = if (q.length >= 2) {
            try {
                val items = json.parseToJsonElement(api.get("bottles", mapOf("q" to q.take(100))).body).jsonObject["items"]
                items?.let { json.decodeFromJsonElement(ListSerializer(Bottle.serializer()), it) }.orEmpty()
            } catch (_: IOException) {
                emptyList() // offline: what's on the phone
            }
        } else emptyList()
        return (here + others).distinctBy { it.id }.sortedBy { it.name.lowercase() }.take(50)
    }

    // My changes: on the phone at once, then up through the queue

    /**
     * A new bottle (`pending`: only I and the groups I share it with see it until the catalogue admin approves it),
     * with me as holder ("Fles van") and its front-label photo kept on the phone until it's sent.
     */
    suspend fun addBottle(draft: BottleDraft, labelJpeg: ByteArray?): String {
        val store = requireStore()
        val me = store.userId
        val myName = store.data.value.me?.profile?.displayName
        val id = newId()
        val bottle = Bottle(
            id = id, name = draft.name, brand = draft.brand, distillery = draft.distillery, kind = draft.kind,
            country = draft.country, region = draft.region, ageYears = draft.ageYears, abv = draft.abv,
            volumeCl = draft.volumeCl, caskTypes = draft.caskTypes, features = draft.features, peated = draft.peated,
            flavorProfile = draft.flavorProfile, status = "pending", visibility = "groups",
            createdBy = Person(me, myName), holders = listOf(Holder(me, myName, me)),
            labelPhoto = labelJpeg?.let { PhotoLink(keepPhoto(it)) }, editedAt = now(),
        )
        store.update { it.copy(bottles = it.bottles + (id to bottle), queue = it.queue.add(SyncQueue.Item(SyncQueue.Kind.bottle, id))) }
        Sync.kick()
        return id
    }

    suspend fun addTasting(tasting: NewTasting) {
        val store = requireStore()
        val row = Tasting(
            id = tasting.id, bottleId = tasting.bottleId, userId = store.userId, groupId = tasting.groupId,
            scoreHalfSteps = tasting.scoreHalfSteps, nose = tasting.nose.ifBlank { null },
            palate = tasting.palate.ifBlank { null }, finish = tasting.finish.ifBlank { null },
            flavorWords = tasting.flavorWords, pricePaidEur = tasting.pricePaidEur,
            // At most milliseconds: the server reads up to 6 decimals, an Instant may print 9.
            tastedAt = Instant.parse(tasting.tastedAt).truncatedTo(ChronoUnit.MILLIS).toString(), editedAt = now(),
        )
        // A group mate's bottle is kept with my data, so my journal still shows it if the group's snapshot goes.
        val bottle = localBottles()[tasting.bottleId]
        store.update { d ->
            d.copy(
                tastings = d.tastings + (row.id to row),
                bottles = if (bottle != null && bottle.id !in d.bottles) d.bottles + (bottle.id to bottle) else d.bottles,
                queue = d.queue.add(SyncQueue.Item(SyncQueue.Kind.tasting, row.id)),
            )
        }
        Sync.kick()
    }

    suspend fun deleteTasting(id: String) {
        requireStore().update { it.copy(tastings = it.tastings - id, queue = it.queue.deleteTasting(id)) }
        Sync.kick()
    }

    /** A refused change: send it again in the next round. */
    suspend fun retry(item: SyncQueue.Item) {
        requireStore().update { it.copy(queue = it.queue.retry(item)) }
        Sync.kick()
    }

    /** Stop sending a refused change; the phone keeps its copy. */
    suspend fun drop(item: SyncQueue.Item) {
        requireStore().update { it.copy(queue = it.queue.drop(item)) }
    }

    // Photos: kept on the phone by SHA-256 (docs/spec/03-sync.md §8)

    internal fun photoFile(sha256: String): File = File(photosDir, "$sha256.jpg")

    /** Keeps a JPEG on the phone and gives its SHA-256. */
    internal fun keepPhoto(jpeg: ByteArray): String {
        val sha = Api.sha256(jpeg)
        val file = photoFile(sha)
        if (!file.exists()) {
            val temp = File(photosDir, "$sha.tmp")
            temp.writeBytes(jpeg)
            temp.renameTo(file)
        }
        return sha
    }

    /** The label photo for the image loader: the file on the phone, else its signed link (valid an hour). */
    fun labelPhoto(bottle: Bottle?): String? {
        val photo = bottle?.labelPhoto ?: return null
        val file = photoFile(photo.sha256)
        return if (file.exists()) "file://" + file.absolutePath else photo.url
    }

    fun newId(): String = UUID.randomUUID().toString()

    /** ISO 8601 in UTC with milliseconds, as the API wants (`2026-11-29T18:04:12.345Z`). */
    internal fun now(): String = Instant.now().truncatedTo(ChronoUnit.MILLIS).toString()
}

/** The bottle form's values before submitting. */
data class BottleDraft(
    val name: String,
    val brand: String? = null,
    val distillery: String? = null,
    val kind: String? = null,
    val country: String? = null,
    val region: String? = null,
    val ageYears: Int? = null,
    val abv: Double? = null,
    val volumeCl: Double? = null,
    val caskTypes: List<String> = emptyList(),
    val features: List<String> = emptyList(),
    val peated: Boolean? = null,
    val flavorProfile: String? = null,
)
