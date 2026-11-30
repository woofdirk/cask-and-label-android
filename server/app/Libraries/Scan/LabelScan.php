<?php

namespace App\Libraries\Scan;

use App\Libraries\Failure;
use App\Libraries\Input;
use App\Libraries\PremiumRules;
use Webweaver\Core\Libraries\Premium\DailyQuota;

/**
 * `POST /scan` for one account (docs/spec/01-rights.md P-4, 02-api.md §8): only with Premium or the trial, at most
 * `aiScansPerDay` per day (Europe/Brussels days). A scan that didn't run (timeout, AI unavailable) doesn't count.
 * What comes back passes the same checks as `PUT /bottles`; anything else is left out.
 */
final class LabelScan
{
    public function __construct(private readonly int $userId, private readonly LabelReader $reader)
    {
    }

    /**
     * @return array{result: array<string, mixed>, confidence: array<string, float>}
     *
     * @throws Failure 403 premium_required, 429 scan_limit (with retryAfter), 504 scan_timeout, 503 scan_unavailable
     */
    public function scan(string $jpeg): array
    {
        if (! (new PremiumRules($this->userId))->isPremium()) {
            throw new Failure(403, 'premium_required');
        }
        $quota = new DailyQuota(PremiumRules::AI_SCAN, config('CaskAndLabel')->aiScansPerDay);
        if (! $quota->take($this->userId)) {
            throw new ScanLimit($quota->secondsUntilReset());
        }
        try {
            $fields = $this->reader->read($jpeg);
        } catch (ScanFailure $e) {
            $quota->giveBack($this->userId);
            log_message('warning', 'scan-failed: {reason} {message}', ['reason' => $e->reason, 'message' => $e->getMessage()]);

            throw $e->reason === ScanFailure::TIMEOUT ? new Failure(504, 'scan_timeout') : new Failure(503, 'scan_unavailable');
        }

        return self::clean($fields);
    }

    /**
     * Keeps the fields that were found and pass the bottle's checks; confidence clamped to 0–1.
     *
     * @param array<string, mixed> $fields
     */
    public static function clean(array $fields): array
    {
        $found = [];
        $sure  = [];
        foreach (ClaudeLabelReader::FIELDS as $field => $type) {
            $value = $fields[$field]['value'] ?? null;
            if (is_string($value)) {
                $value = trim($value) === '' ? null : trim($value);
            }
            if ($value === null || $value === []) {
                continue;
            }
            $found[$field] = $value;
            $sure[$field]  = max(0.0, min(1.0, (float) ($fields[$field]['confidence'] ?? 0)));
        }
        // The bottle's own checks (lengths, ranges, list sizes); `name` stands in when it wasn't read.
        [, $errors] = Input::bottle($found + ['name' => 'x']);
        foreach (array_keys($errors) as $field) {
            unset($found[$field], $sure[$field]);
        }

        return ['result' => $found, 'confidence' => $sure];
    }
}
