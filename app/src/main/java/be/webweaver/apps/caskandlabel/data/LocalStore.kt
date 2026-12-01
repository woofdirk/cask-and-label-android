package be.webweaver.apps.caskandlabel.data

import be.webweaver.apps.caskandlabel.core.SyncQueue
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.withContext
import kotlinx.serialization.KSerializer
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.Json
import java.io.File

/**
 * The phone's working copy of one account (docs/spec/03-sync.md §1): everything shown comes from here, so it stays
 * visible and editable without a connection. A failed or refused sync never deletes anything in it.
 */
@Serializable
data class AccountData(
    /** The last `GET /me`, so the app opens without a connection. */
    val me: Me? = null,
    /** My own bottles, group mates' bottles on my list, and bottles I tasted from a group (keyed by id). */
    val bottles: Map<String, Bottle> = emptyMap(),
    /** My own tastings (keyed by id); others' come from the group snapshots. */
    val tastings: Map<String, Tasting> = emptyMap(),
    /** `GET /me/data` done once for this account on this phone. */
    val restored: Boolean = false,
    /** Where `GET /me/changes` goes on. */
    val changesCursor: String? = null,
    /** What still has to go up. */
    val queue: SyncQueue = SyncQueue(),
)

/** A group snapshot as kept: with its ETag and when it was fetched (its photo links last an hour). */
@Serializable
data class KeptSnapshot(val snapshot: Snapshot, val etag: String?, val fetchedAt: String)

/** My groups and what they share with me, as last fetched (§5). Replaced, never merged. */
@Serializable
data class GroupsData(
    val groups: List<GroupSummary> = emptyList(),
    val snapshots: Map<String, KeptSnapshot> = emptyMap(),
)

/**
 * The working copy on disk: `files/accounts/<userId>/` with `data.json` (own data and the queue) and `groups.json`
 * (the snapshots, which can be bigger and change on their own). One queue per account: changes made with account A
 * never go up with account B. Every change is written at once, atomically (temp file, then rename).
 */
class LocalStore(val userId: String, dir: File, private val json: Json) {
    private val folder = File(dir, userId).apply { mkdirs() }
    private val dataFile = File(folder, "data.json")
    private val groupsFile = File(folder, "groups.json")
    private val lock = Mutex()

    private val _data = MutableStateFlow(read(dataFile, AccountData.serializer()) ?: AccountData())
    val data: StateFlow<AccountData> = _data.asStateFlow()

    private val _groups = MutableStateFlow(read(groupsFile, GroupsData.serializer()) ?: GroupsData())
    val groups: StateFlow<GroupsData> = _groups.asStateFlow()

    suspend fun update(change: (AccountData) -> AccountData): AccountData = lock.withLock {
        val next = change(_data.value)
        if (next != _data.value) {
            write(dataFile, AccountData.serializer(), next)
            _data.value = next
        }
        next
    }

    suspend fun updateGroups(change: (GroupsData) -> GroupsData): GroupsData = lock.withLock {
        val next = change(_groups.value)
        if (next != _groups.value) {
            write(groupsFile, GroupsData.serializer(), next)
            _groups.value = next
        }
        next
    }

    private fun <T> read(file: File, serializer: KSerializer<T>): T? =
        // A file that can't be read (an older format) starts empty; the next pull fills it again.
        runCatching { if (file.exists()) json.decodeFromString(serializer, file.readText()) else null }.getOrNull()

    private suspend fun <T> write(file: File, serializer: KSerializer<T>, value: T) = withContext(Dispatchers.IO) {
        val temp = File(file.parentFile, file.name + ".tmp")
        temp.writeText(json.encodeToString(serializer, value))
        if (!temp.renameTo(file)) {
            file.delete()
            temp.renameTo(file)
        }
    }
}
