package be.webweaver.apps.caskandlabel.core

import kotlinx.serialization.Serializable

/**
 * Changes waiting to go to the server, for one account (docs/spec/03-sync.md §3; the same logic as iOS
 * `CaskCore.SyncQueue`). Pure logic: the app stores it as JSON and does the sending; this type decides what waits,
 * in which order, and what was refused. The latest state of an item is read from the phone when it's sent.
 */
@Serializable
data class SyncQueue(
    val pending: List<Item> = emptyList(),
    val rejected: List<Rejection> = emptyList(),
) {
    @Serializable
    enum class Kind(val rank: Int) {
        // Deletions first (a re-upload never brings back what was removed), then bottles, then tastings (a tasting
        // needs its bottle on the server).
        deleteTasting(0), deleteBottle(1), leaveBottle(2), bottle(3), tasting(4),
    }

    @Serializable
    data class Item(val kind: Kind, val id: String)

    /** A change the server refused: it waits apart until it's retried or dropped. [at] is ISO 8601. */
    @Serializable
    data class Rejection(val item: Item, val reason: String, val at: String)

    val isEmpty: Boolean get() = pending.isEmpty() && rejected.isEmpty()

    /** The order of sending; within a kind, the order they were added. */
    val ordered: List<Item> get() = pending.withIndex().sortedWith(compareBy({ it.value.kind.rank }, { it.index })).map { it.value }

    /** Whether a save or delete of this row still waits (then a server copy doesn't overwrite the phone's, §6). */
    fun waitsFor(id: String): Boolean = pending.any { it.id == id } || rejected.any { it.item.id == id }

    /** Adds a change once. A newer change of the same item replaces an earlier refusal of it. */
    fun add(item: Item): SyncQueue = SyncQueue(
        pending = if (item in pending) pending else pending + item,
        rejected = rejected.filterNot { it.item == item },
    )

    /** A deleted tasting: its save no longer needs to go up. */
    fun deleteTasting(id: String): SyncQueue = remove(Item(Kind.tasting, id)).add(Item(Kind.deleteTasting, id))

    /** A deleted bottle of my own; [tastings] are its tastings, whose saves are dropped as well. */
    fun deleteBottle(id: String, tastings: List<String>): SyncQueue =
        tastings.fold(remove(Item(Kind.bottle, id))) { q, t -> q.remove(Item(Kind.tasting, t)) }.add(Item(Kind.deleteBottle, id))

    /** A group mate's bottle taken off my list. */
    fun leaveBottle(id: String): SyncQueue = remove(Item(Kind.bottle, id)).add(Item(Kind.leaveBottle, id))

    /** The server has it. */
    fun complete(item: Item): SyncQueue = remove(item)

    /** The server refused it: park it with the reason, so the rest goes on. */
    fun reject(item: Item, reason: String, at: String): SyncQueue = SyncQueue(
        pending = pending - item,
        rejected = rejected.filterNot { it.item == item } + Rejection(item, reason, at),
    )

    /** Try a refused change again in the next round. */
    fun retry(item: Item): SyncQueue {
        if (rejected.none { it.item == item }) return this
        return SyncQueue(pending = if (item in pending) pending else pending + item, rejected = rejected.filterNot { it.item == item })
    }

    /** Stop sending this change; what is on the phone stays as it is. */
    fun drop(item: Item): SyncQueue = remove(item)

    private fun remove(item: Item) = SyncQueue(pending - item, rejected.filterNot { it.item == item })
}

/** What a round does with the server's answer to one item (docs/spec/03-sync.md §3, "Answers"). */
enum class SyncOutcome {
    /** Out of the queue: stored, or nothing left to send (`410 gone`). */
    DONE,

    /** Park this item with the reason and go on with the rest. */
    REFUSED,

    /** Stop the round and keep everything: no connection, server trouble, too many requests, or signed out. */
    STOP;

    companion object {
        /** [status] null = no answer at all (no connection, timeout). */
        fun of(status: Int?): SyncOutcome = when {
            status == null -> STOP
            status in 200..299 || status == 410 -> DONE
            status == 401 || status == 429 || status == 408 || status >= 500 -> STOP
            else -> REFUSED
        }
    }
}

/** Which copy of my own row wins when a server copy comes down (docs/spec/03-sync.md §4 and §6). */
object SyncMerge {
    /**
     * The server's row replaces the phone's unless its edit is older, **and never while a change of that row still
     * waits** in the queue: then the sending decides (newest `editedAt` wins there). An equal `editedAt` takes the
     * server's row: the server changes rows without an edit too (leaving a group makes my tastings in it private).
     * Times are ISO 8601; a missing time counts as oldest.
     */
    fun serverWins(phoneEditedAt: String?, serverEditedAt: String?, phoneHasRow: Boolean, waiting: Boolean): Boolean {
        if (waiting) return false
        if (!phoneHasRow) return true
        val phone = phoneEditedAt?.let { runCatching { java.time.Instant.parse(it) }.getOrNull() } ?: return true
        val server = serverEditedAt?.let { runCatching { java.time.Instant.parse(it) }.getOrNull() } ?: return false
        return !server.isBefore(phone)
    }
}
