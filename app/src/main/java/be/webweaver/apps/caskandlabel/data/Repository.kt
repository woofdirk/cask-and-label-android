package be.webweaver.apps.caskandlabel.data

import android.content.Context
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.serialization.builtins.ListSerializer
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import kotlinx.serialization.json.put
import java.time.Instant
import java.util.UUID
import java.util.concurrent.ConcurrentHashMap

/**
 * Every server call, made as the signed-in account; the server decides what comes back (a member of group A never
 * sees group B). The Cask & Label API (docs/spec/02-api.md): my own data from `GET /me/data`, what my groups share
 * from their snapshots (docs/spec/03-sync.md §5–6).
 */
object Repository {
    private lateinit var store: SessionStore
    private lateinit var api: Api

    private val _signedIn = MutableStateFlow(false)

    /** True while there is a session token; false after signing out or when the server ended the session. */
    val signedIn: StateFlow<Boolean> = _signedIn.asStateFlow()

    @Volatile private var token: String? = null
    @Volatile private var me: Me? = null

    val currentUserId: String? get() = me?.user?.id
    val currentEmail: String? get() = me?.user?.email

    fun init(context: Context) {
        if (::api.isInitialized) return
        store = SessionStore(context.applicationContext)
        token = store.read()
        api = Api(tokens = { token }, onSignedOut = { forget() })
        _signedIn.value = token != null
    }

    private val json get() = api.json

    // Account (docs/spec/02-api.md §2–3)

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
        store.write(answer.token)
        me = Me(answer.user)
        _signedIn.value = true
    }

    /** The code from the confirmation mail. */
    suspend fun verify(code: String) {
        api.send("POST", "auth/verify", buildJsonObject { put("code", code.trim()) }.toString())
    }

    suspend fun resendCode() {
        api.send("POST", "auth/verify/send")
    }

    suspend fun signOut() {
        runCatching { api.send("POST", "auth/logout") }
        forget()
    }

    private fun forget() {
        token = null
        me = null
        snapshots.clear()
        store.clear()
        _signedIn.value = false
    }

    /** The account, its profile (null until made) and Premium. */
    suspend fun me(): Me = json.decodeFromString(Me.serializer(), api.get("me").body).also { me = it }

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

    // Groups (§4)

    suspend fun groups(): List<GroupSummary> {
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

    /** Your tastings in the group become private again (same choice as the iOS app). */
    suspend fun leaveGroup(groupId: String) {
        api.send("POST", "groups/$groupId/leave", buildJsonObject { put("keepAsPrivate", true) }.toString())
        snapshots.remove(groupId)
    }

    // What I may see: my own data and my groups' snapshots

    /** A group's snapshot, asked with its ETag: unchanged → the copy kept here (docs/spec/03-sync.md §5). */
    private val snapshots = ConcurrentHashMap<String, Pair<Snapshot, Pair<String?, Instant>>>()

    suspend fun snapshot(groupId: String): Snapshot {
        val kept = snapshots[groupId]
        // Signed photo links last an hour: an older copy is asked again in full.
        val fresh = kept != null && kept.second.second.isAfter(Instant.now().minusSeconds(50 * 60))
        val response = api.get("groups/$groupId/snapshot", ifNoneMatch = if (fresh) kept?.let { it.second.first } else null)
        if (response.status == 304 && kept != null) return kept.first
        val snapshot = json.decodeFromString(Snapshot.serializer(), response.body)
        snapshots[groupId] = snapshot to (response.etag to Instant.now())
        return snapshot
    }

    /** My bottles, others' bottles on my list, and my tastings (`GET /me/data`, all pages). */
    suspend fun myData(): Pair<List<Bottle>, List<Tasting>> {
        val bottles = mutableListOf<Bottle>()
        val tastings = mutableListOf<Tasting>()
        var cursor: String? = null
        do {
            val page = json.parseToJsonElement(api.get("me/data", mapOf("limit" to "500", "cursor" to cursor)).body).jsonObject
            for (item: JsonElement in page["items"]?.jsonArray.orEmpty()) {
                when (item.jsonObject["type"]?.jsonPrimitive?.content) {
                    "bottle" -> bottles += json.decodeFromJsonElement(Bottle.serializer(), item)
                    "tasting" -> tastings += json.decodeFromJsonElement(Tasting.serializer(), item)
                }
            }
            cursor = (page["nextCursor"] as? kotlinx.serialization.json.JsonPrimitive)?.takeIf { it.isString }?.content
        } while (cursor != null)
        return bottles to tastings
    }

    /** Everything you may see: your own tastings (all groups and private) and those shared with your groups. */
    suspend fun visibleTastings(groups: List<GroupSummary>): List<TastingRow> {
        val (myBottles, myTastings) = myData()
        val groupSnapshots = groups.map { snapshot(it.id) }
        val bottles = (myBottles + groupSnapshots.flatMap { it.bottles }).associateBy { it.id }
        val groupNames = groups.associate { it.id to it.name }
        val myName = me?.profile?.displayName
        val rows = LinkedHashMap<String, TastingRow>()
        for (t in groupSnapshots.flatMap { it.tastings } + myTastings) {
            rows[t.id] = t.toRow(bottles[t.bottleId], t.displayName ?: myName.takeIf { t.userId == currentUserId }, groupNames[t.groupId])
        }
        myBottlesCache = myBottles
        return rows.values.sortedByDescending { it.tastedAt }
    }

    private fun Tasting.toRow(bottle: Bottle?, name: String?, groupName: String?) = TastingRow(
        id = id, bottleId = bottleId, userId = userId, groupId = groupId, scoreHalfSteps = scoreHalfSteps,
        nose = nose, palate = palate, finish = finish, flavorWords = flavorWords, pricePaidEur = pricePaidEur,
        tastedAt = tastedAt, bottle = bottle, displayName = name, groupName = groupName,
    )

    // Tastings (§6)

    suspend fun deleteTasting(id: String) {
        api.send("DELETE", "tastings/$id")
    }

    suspend fun addTasting(tasting: NewTasting) {
        val body = TastingPut(
            bottleId = tasting.bottleId, groupId = tasting.groupId, scoreHalfSteps = tasting.scoreHalfSteps,
            nose = tasting.nose.ifBlank { null }, palate = tasting.palate.ifBlank { null }, finish = tasting.finish.ifBlank { null },
            flavorWords = tasting.flavorWords, pricePaidEur = tasting.pricePaidEur,
            // At most milliseconds: the server reads up to 6 decimals, an Instant may print 9.
            tastedAt = Instant.parse(tasting.tastedAt).truncatedTo(java.time.temporal.ChronoUnit.MILLIS).toString(), editedAt = now(),
        )
        api.send("PUT", "tastings/${tasting.id}", json.encodeToString(TastingPut.serializer(), body))
    }

    // Bottles (§5)

    @Volatile private var myBottlesCache: List<Bottle> = emptyList()

    suspend fun bottle(id: String): Bottle? = try {
        json.decodeFromJsonElement(Bottle.serializer(), json.parseToJsonElement(api.get("bottles/$id").body).jsonObject["bottle"]!!)
    } catch (e: ApiException) {
        if (e.status == 404) null else throw e
    }

    /**
     * Bottles you may see whose name, brand or distillery matches: your own (from the last refresh) and others'
     * (`GET /bottles?q=`, at least 2 characters). Without a query: your own.
     */
    suspend fun searchBottles(query: String): List<Bottle> {
        val q = query.trim()
        val mine = myBottlesCache.filter {
            q.isEmpty() || listOfNotNull(it.name, it.brand, it.distillery).any { field -> field.contains(q, ignoreCase = true) }
        }
        val others = if (q.length >= 2) {
            val items = json.parseToJsonElement(api.get("bottles", mapOf("q" to q.take(100))).body).jsonObject["items"]
            items?.let { json.decodeFromJsonElement(ListSerializer(Bottle.serializer()), it) }.orEmpty()
        } else emptyList()
        return (mine + others).distinctBy { it.id }.sortedBy { it.name.lowercase() }.take(50)
    }

    /**
     * Submits a bottle (`pending`: only you and the groups you share it with see it until the catalogue admin
     * approves it), with you as holder ("Fles van"), then its front-label photo if the server asks for it.
     */
    suspend fun addBottle(draft: BottleDraft, labelJpeg: ByteArray?): String {
        val user = currentUserId ?: error("not signed in")
        val id = newId()
        val body = BottlePut(
            name = draft.name, brand = draft.brand, distillery = draft.distillery, kind = draft.kind, country = draft.country,
            region = draft.region, ageYears = draft.ageYears, abv = draft.abv, volumeCl = draft.volumeCl,
            caskTypes = draft.caskTypes, features = draft.features, peated = draft.peated, flavorProfile = draft.flavorProfile,
            holders = listOf(user), labelPhoto = labelJpeg?.let { Sha(Api.sha256(it)) }, editedAt = now(),
        )
        val answer = json.decodeFromString(BottlePutAnswer.serializer(), api.send("PUT", "bottles/$id", json.encodeToString(BottlePut.serializer(), body)).body)
        if (labelJpeg != null && "label" in answer.upload) {
            api.putJpeg("bottles/$id/label/file", labelJpeg)
        }
        myBottlesCache = myBottlesCache + answer.bottle
        return id
    }

    fun newId(): String = UUID.randomUUID().toString()

    /** ISO 8601 in UTC with milliseconds, as the API wants (`2026-11-29T18:04:12.345Z`). */
    private fun now(): String = Instant.now().truncatedTo(java.time.temporal.ChronoUnit.MILLIS).toString()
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
