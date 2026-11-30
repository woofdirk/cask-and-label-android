<?php

namespace App\Libraries;

/**
 * One database transaction around [work], for the actions of 01-rights.md §5. Any failed statement throws (CodeIgniter
 * by default only marks a transaction failed and returns false, which would let the rest commit), and any exception,
 * a Failure included, rolls everything back and is thrown on. Afterwards the connection's transaction status is clean
 * again, so later writes in the same request (or test run) aren't rolled back with it.
 */
final class Transaction
{
    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public static function run(callable $work): mixed
    {
        $db       = db_connect();
        $previous = (fn () => $this->transException)->call($db);
        $db->transException(true);
        $db->transBegin();
        try {
            $result = $work();
            $db->transCommit();

            return $result;
        } catch (\Throwable $e) {
            $db->transRollback();
            // In strict mode a failed statement marks the connection's transactions as failed for good: every later
            // transStart/transComplete would roll back without a word. This action is over; the next starts clean.
            $db->resetTransStatus();

            throw $e;
        } finally {
            $db->transException($previous);
        }
    }
}
