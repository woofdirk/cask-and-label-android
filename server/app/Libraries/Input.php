<?php

namespace App\Libraries;

use Webweaver\Core\Libraries\Sync\EditTime;
use Webweaver\Core\Libraries\Uuid;

/**
 * Checks and cleans the writable fields of bottles and tastings (docs/spec/02-api.md §5–6). Texts are trimmed and an
 * empty text becomes null; the stored, cleaned values are what the answers return. Each parse gives the table's
 * columns, or the fields that were wrong (`422 invalid_field`).
 */
final class Input
{
    public const FLAVOR_PROFILES = ['Licht & Bloemig', 'Fruitig & Kruidig', 'Vol & Rond', 'Krachtig & Rokerig'];

    /** @var array<string, string> field => error code */
    private array $errors = [];

    private function __construct(private readonly array $in)
    {
    }

    /**
     * `PUT /bottles/{id}`: the bottle's own columns (not holders or photos).
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>} [columns, errors]
     */
    public static function bottle(array $in): array
    {
        $p    = new self($in);
        $cols = [
            'name'           => $p->text('name', 200, required: true),
            'brand'          => $p->text('brand', 100),
            'distillery'     => $p->text('distillery', 100),
            'kind'           => $p->text('kind', 100),
            'country'        => $p->text('country', 100),
            'region'         => $p->text('region', 100),
            'place'          => $p->text('place', 100),
            'owner'          => $p->text('owner', 100),
            'description'    => $p->text('description', 4000),
            'label_text'     => $p->text('labelText', 4000),
            'barcode'        => $p->text('barcode', 64),
            'website'        => $p->url('website'),
            'article_url'    => $p->url('articleUrl'),
            'cask_types'     => $p->list('caskTypes'),
            'cask_details'   => $p->list('caskDetails'),
            'features'       => $p->list('features'),
            'flavor_words'   => $p->list('flavorWords'),
            'sources'        => $p->list('sources'),
            'age_years'      => $p->int('ageYears', 0, 100),
            'vintage'        => $p->int('vintage', 1800, 2200),
            'founded'        => $p->int('founded', 1500, 2200),
            'abv'            => $p->decimal('abv', 0, 100, 1),
            'volume_cl'      => $p->decimal('volumeCl', 0, 10000, 1, exclusiveMin: true),
            'peated'         => $p->bool('peated'),
            'flavor_profile' => $p->choice('flavorProfile', self::FLAVOR_PROFILES),
            'visibility'     => $p->choice('visibility', ['private', 'groups']) ?? 'groups',
        ];

        return [$cols, $p->errors];
    }

    /**
     * `PUT /tastings/{id}`: the tasting's own columns. `groupId` must be sent (null = private).
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>} [columns, errors]
     */
    public static function tasting(array $in): array
    {
        $p    = new self($in);
        $cols = [
            'bottle_id'        => $p->uuid('bottleId', required: true),
            'group_id'         => $p->uuid('groupId', mustBeSent: true),
            'score_half_steps' => $p->int('scoreHalfSteps', 2, 20, required: true),
            'nose'             => $p->text('nose', 4000),
            'palate'           => $p->text('palate', 4000),
            'finish'           => $p->text('finish', 4000),
            'flavor_words'     => $p->list('flavorWords'),
            'price_paid_eur'   => $p->decimal('pricePaidEur', 0, 100000, 2),
            'tasted_at'        => $p->time('tastedAt', required: true),
        ];

        return [$cols, $p->errors];
    }

    /** `editedAt`, required on every write (03-sync.md §4); null when missing or unreadable. */
    public static function editedAt(array $in): ?string
    {
        return is_string($in['editedAt'] ?? null) ? EditTime::parse($in['editedAt']) : null;
    }

    // ------------------------------------------------------------------ one field each

    private function text(string $key, int $max, bool $required = false): ?string
    {
        $value = $this->in[$key] ?? null;
        if ($value === null) {
            return $this->missing($key, $required);
        }
        if (! is_string($value)) {
            return $this->wrong($key);
        }
        $value = trim($value);
        if ($value === '') {
            return $this->missing($key, $required);
        }

        return mb_strlen($value) <= $max ? $value : $this->wrong($key);
    }

    private function url(string $key): ?string
    {
        $value = $this->text($key, 500);
        if ($value === null) {
            return null;
        }
        $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));

        return (filter_var($value, FILTER_VALIDATE_URL) !== false && in_array($scheme, ['http', 'https'], true)) ? $value : $this->wrong($key);
    }

    /** A list of at most 50 texts of at most 60 characters, stored as JSON; missing = []. */
    private function list(string $key): string
    {
        $value = $this->in[$key] ?? [];
        if (! is_array($value) || ! array_is_list($value) || count($value) > 50) {
            $this->wrong($key);

            return '[]';
        }
        $out = [];
        foreach ($value as $item) {
            if (! is_string($item) || mb_strlen(trim($item)) > 60) {
                $this->wrong($key);

                return '[]';
            }
            if (trim($item) !== '') {
                $out[] = trim($item);
            }
        }

        return json_encode($out, JSON_UNESCAPED_UNICODE);
    }

    private function int(string $key, int $min, int $max, bool $required = false): ?int
    {
        $value = $this->in[$key] ?? null;
        if ($value === null) {
            return $this->missing($key, $required);
        }

        return (is_int($value) && $value >= $min && $value <= $max) ? $value : $this->wrong($key);
    }

    private function decimal(string $key, float $min, float $max, int $places, bool $exclusiveMin = false): ?string
    {
        $value = $this->in[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (! is_int($value) && ! is_float($value)) {
            return $this->wrong($key);
        }
        $value = (float) $value;
        $tooLow = $exclusiveMin ? $value <= $min : $value < $min;
        if ($tooLow || $value > $max || abs(round($value, $places) - $value) > 1e-9) {
            return $this->wrong($key);
        }

        return number_format($value, $places, '.', '');
    }

    private function bool(string $key): ?bool
    {
        $value = $this->in[$key] ?? null;

        return ($value === null || is_bool($value)) ? $value : $this->wrong($key);
    }

    private function choice(string $key, array $allowed): ?string
    {
        $value = $this->in[$key] ?? null;
        if ($value === null) {
            return null;
        }

        return in_array($value, $allowed, true) ? $value : $this->wrong($key);
    }

    private function uuid(string $key, bool $required = false, bool $mustBeSent = false): ?string
    {
        if ($mustBeSent && ! array_key_exists($key, $this->in)) {
            return $this->wrong($key);
        }
        $value = $this->in[$key] ?? null;
        if ($value === null) {
            return $this->missing($key, $required);
        }

        return (is_string($value) && Uuid::isValid($value)) ? strtolower($value) : $this->wrong($key);
    }

    private function time(string $key, bool $required = false): ?string
    {
        $value = $this->in[$key] ?? null;
        if ($value === null) {
            return $this->missing($key, $required);
        }
        $parsed = is_string($value) ? EditTime::parse($value) : null;

        return $parsed ?? $this->wrong($key);
    }

    private function missing(string $key, bool $required): null
    {
        if ($required) {
            $this->errors[$key] = 'invalid_field';
        }

        return null;
    }

    private function wrong(string $key): null
    {
        $this->errors[$key] = 'invalid_field';

        return null;
    }
}
