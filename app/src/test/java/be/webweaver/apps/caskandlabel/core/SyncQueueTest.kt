package be.webweaver.apps.caskandlabel.core

import be.webweaver.apps.caskandlabel.core.SyncQueue.Item
import be.webweaver.apps.caskandlabel.core.SyncQueue.Kind
import kotlinx.serialization.json.Json
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** Mirrors iOS `SyncQueueTests` (CaskCore), plus the answer outcomes and the merge rule of docs/spec/03-sync.md. */
class SyncQueueTest {
    private val bottle = "b-1"
    private val tasting = "t-1"
    private val other = "t-2"
    private val now = "2026-12-01T10:00:00.000Z"

    @Test fun addsOnceAndKeepsOrder() {
        val q = SyncQueue().add(Item(Kind.tasting, tasting)).add(Item(Kind.bottle, bottle)).add(Item(Kind.tasting, tasting))
        assertEquals(2, q.pending.size)
        // Bottles go up before tastings.
        assertEquals(listOf(Item(Kind.bottle, bottle), Item(Kind.tasting, tasting)), q.ordered)
    }

    @Test fun deletionsGoFirst() {
        val q = SyncQueue().add(Item(Kind.bottle, bottle)).leaveBottle("b-2").deleteTasting(tasting)
        assertEquals(listOf(Kind.deleteTasting, Kind.leaveBottle, Kind.bottle), q.ordered.map { it.kind })
    }

    @Test fun withinAKindTheOrderOfAdding() {
        val q = SyncQueue().add(Item(Kind.tasting, other)).add(Item(Kind.bottle, bottle)).add(Item(Kind.tasting, tasting))
        assertEquals(listOf(Item(Kind.bottle, bottle), Item(Kind.tasting, other), Item(Kind.tasting, tasting)), q.ordered)
    }

    @Test fun deletingATastingDropsItsSave() {
        val q = SyncQueue().add(Item(Kind.tasting, tasting)).deleteTasting(tasting)
        assertEquals(listOf(Item(Kind.deleteTasting, tasting)), q.ordered)
    }

    @Test fun deletingABottleDropsItsSavesAndItsTastings() {
        val q = SyncQueue().add(Item(Kind.bottle, bottle)).add(Item(Kind.tasting, tasting)).add(Item(Kind.tasting, other))
            .deleteBottle(bottle, tastings = listOf(tasting))
        assertEquals(listOf(Item(Kind.deleteBottle, bottle), Item(Kind.tasting, other)), q.ordered)
    }

    @Test fun leavingABottleDropsItsSave() {
        val q = SyncQueue().add(Item(Kind.bottle, bottle)).leaveBottle(bottle)
        assertEquals(listOf(Item(Kind.leaveBottle, bottle)), q.ordered)
    }

    @Test fun aRejectionIsParkedAndTheRestStays() {
        val q = SyncQueue().add(Item(Kind.bottle, bottle)).add(Item(Kind.tasting, tasting))
            .reject(Item(Kind.bottle, bottle), "bottle_locked", now)
        assertEquals(listOf(Item(Kind.tasting, tasting)), q.ordered)
        assertEquals(listOf(SyncQueue.Rejection(Item(Kind.bottle, bottle), "bottle_locked", now)), q.rejected)
        assertFalse(q.isEmpty)
        assertTrue(q.waitsFor(bottle))
    }

    @Test fun retryPutsARejectionBack() {
        var q = SyncQueue().add(Item(Kind.bottle, bottle)).reject(Item(Kind.bottle, bottle), "x", now).retry(Item(Kind.bottle, bottle))
        assertTrue(q.rejected.isEmpty())
        assertEquals(listOf(Item(Kind.bottle, bottle)), q.ordered)
        // Retrying something that was not refused does nothing.
        q = q.retry(Item(Kind.tasting, tasting))
        assertEquals(1, q.pending.size)
    }

    @Test fun aNewChangeReplacesItsRejection() {
        val q = SyncQueue().add(Item(Kind.bottle, bottle)).reject(Item(Kind.bottle, bottle), "x", now).add(Item(Kind.bottle, bottle))
        assertTrue(q.rejected.isEmpty())
        assertEquals(1, q.pending.size)
    }

    @Test fun dropAndComplete() {
        val q = SyncQueue().add(Item(Kind.bottle, bottle)).add(Item(Kind.tasting, tasting))
            .reject(Item(Kind.bottle, bottle), "x", now).drop(Item(Kind.bottle, bottle)).complete(Item(Kind.tasting, tasting))
        assertTrue(q.isEmpty)
        assertFalse(q.waitsFor(bottle))
    }

    @Test fun roundTripsThroughJSON() {
        val q = SyncQueue().add(Item(Kind.bottle, bottle)).reject(Item(Kind.bottle, bottle), "x", now).deleteTasting(tasting)
        val text = Json.encodeToString(SyncQueue.serializer(), q)
        assertEquals(q, Json.decodeFromString(SyncQueue.serializer(), text))
        // The kinds keep the iOS names.
        assertTrue(text.contains("\"deleteTasting\""))
    }

    @Test fun answersDecideTheOutcome() {
        assertEquals(SyncOutcome.DONE, SyncOutcome.of(200))
        assertEquals(SyncOutcome.DONE, SyncOutcome.of(201))
        assertEquals(SyncOutcome.DONE, SyncOutcome.of(204))
        assertEquals(SyncOutcome.DONE, SyncOutcome.of(410)) // deleted elsewhere: nothing left to send
        for (stop in listOf(null, 401, 408, 429, 500, 503)) assertEquals("$stop", SyncOutcome.STOP, SyncOutcome.of(stop))
        for (refused in listOf(400, 403, 404, 409, 413, 422)) assertEquals("$refused", SyncOutcome.REFUSED, SyncOutcome.of(refused))
    }

    @Test fun theNewestEditWinsUnlessAChangeWaits() {
        val older = "2026-12-01T10:00:00.000Z"
        val newer = "2026-12-01T10:00:00.001Z"
        assertTrue(SyncMerge.serverWins(null, older, phoneHasRow = false, waiting = false))
        assertTrue(SyncMerge.serverWins(older, newer, phoneHasRow = true, waiting = false))
        assertFalse(SyncMerge.serverWins(newer, older, phoneHasRow = true, waiting = false))
        // Same edit, changed on the server (left the group → private): the server's row.
        assertTrue(SyncMerge.serverWins(older, older, phoneHasRow = true, waiting = false))
        // A change still in the queue: the phone keeps its copy, the sending decides.
        assertFalse(SyncMerge.serverWins(older, newer, phoneHasRow = true, waiting = true))
        assertFalse(SyncMerge.serverWins(null, newer, phoneHasRow = false, waiting = true))
    }
}
