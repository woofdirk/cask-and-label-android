<?php

namespace App\Libraries\Scan;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\APITimeoutException;
use Anthropic\Core\Exceptions\InternalServerException;
use Anthropic\Core\Exceptions\RateLimitException;
use GuzzleHttp\Client as Guzzle;
use Psr\Http\Client\ClientInterface;

/**
 * The AI label scan (docs/spec/02-api.md §8): one photo to Claude with a fixed prompt, a fixed JSON schema back.
 *
 * - Model and effort come from `Config\CaskAndLabel` (`scanModel`, `scanEffort`); the key is ANTHROPIC_API_KEY in
 *   .env, never anywhere else.
 * - Structured output: the answer always matches the schema below; values the label doesn't show are null.
 * - Server-side refusal fallbacks are on ("default"): a declined request is retried on the model's default fallback.
 * - One attempt with a hard timeout (`scanTimeoutSeconds`), no retries, so the phone gets an answer within 30 s.
 * - The photo is sent and forgotten: nothing is stored.
 */
final class ClaudeLabelReader implements LabelReader
{
    /** The bottle fields a label can show, with their JSON types (API names, as in `PUT /bottles`). */
    public const FIELDS = [
        'name'        => 'string',
        'brand'       => 'string',
        'distillery'  => 'string',
        'kind'        => 'string',
        'country'     => 'string',
        'region'      => 'string',
        'place'       => 'string',
        'ageYears'    => 'integer',
        'vintage'     => 'integer',
        'founded'     => 'integer',
        'abv'         => 'number',
        'volumeCl'    => 'number',
        'peated'      => 'boolean',
        'caskTypes'   => 'list',
        'caskDetails' => 'list',
        'features'    => 'list',
        'flavorWords' => 'list',
        'labelText'   => 'string',
    ];

    private const SYSTEM = <<<'TXT'
        You read whisky and spirits bottle labels for Cask & Label, a tasting journal used in Belgium and the Netherlands.
        You get one photo of a label (front, back or box). Fill in each field only from what the photo shows; never guess
        from what you know about the brand. A field the label doesn't show is null, with confidence 0.

        Fields:
        - name: the bottle's own name as printed (e.g. "Lasanta", "12 Year Old Double Wood"), without the brand.
        - brand, distillery: as printed. kind: the style, e.g. "Single Malt", "Blended Malt", "Bourbon", "Rum".
        - country: in Dutch ("Schotland", "Ierland", "Verenigde Staten", "Japan"). region and place: as printed (e.g. "Highland", "Tain").
        - ageYears: the age statement in years. vintage: the distillation year. founded: the year the distillery was founded ("Est. 1843").
        - abv: alcohol by volume in percent, one decimal. volumeCl: the volume in centilitres (70 cl, 0.7 l = 70, 750 ml = 75).
        - peated: true only when the label says peated or smoky; false only when it says unpeated.
        - caskTypes: cask kinds as printed, e.g. "Sherry Cask", "Bourbon Barrel". caskDetails: other cask facts, e.g. "First Fill", "Oloroso".
        - features: printed facts such as "Non Chill-Filtered", "Natural Colour", "Cask Strength", "Single Cask".
        - flavorWords: tasting words printed on the label, at most 10, each one or two words.
        - labelText: all readable text of the label in reading order, as one text, at most 2000 characters.
        Lists hold at most 20 short items. confidence is 0 to 1: how sure you are the value is printed as you give it.
        TXT;

    /** @param ClientInterface|null $transport the HTTP client; tests pass one that records and answers locally */
    public function __construct(private readonly ?ClientInterface $transport = null)
    {
    }

    public function read(string $jpeg): array
    {
        $config = config('CaskAndLabel');
        $client = new Client(
            apiKey: (string) env('ANTHROPIC_API_KEY'),
            requestOptions: [
                'transporter' => $this->transport ?? new Guzzle(['timeout' => $config->scanTimeoutSeconds, 'connect_timeout' => 5]),
                'maxRetries'  => 0,
            ],
        );

        try {
            $message = $client->beta->messages->create(
                model: $config->scanModel,
                maxTokens: 16000,
                system: self::SYSTEM,
                messages: [[
                    'role'    => 'user',
                    'content' => [
                        ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => 'image/jpeg', 'data' => base64_encode($jpeg)]],
                        ['type' => 'text', 'text' => 'Read this label.'],
                    ],
                ]],
                outputConfig: [
                    'effort' => $config->scanEffort,
                    'format' => ['type' => 'json_schema', 'schema' => self::schema()],
                ],
                fallbacks: 'default',
                betas: ['server-side-fallback-2026-07-01'],
            );
        } catch (APITimeoutException $e) {
            throw new ScanFailure(ScanFailure::TIMEOUT, 'scan timed out', $e);
        } catch (RateLimitException | InternalServerException | APIConnectionException $e) {
            // 429, overloaded (529), other 5xx, no connection: try again later.
            throw new ScanFailure(ScanFailure::UNAVAILABLE, get_class($e) . ': ' . $e->getMessage(), $e);
        } catch (APIStatusException $e) {
            // 400/401/403/…: our request or key is wrong. Logged loudly; the phone sees "unavailable".
            log_message('critical', 'scan-request-refused: {class} {message}', ['class' => get_class($e), 'message' => $e->getMessage()]);

            throw new ScanFailure(ScanFailure::UNAVAILABLE, $e->getMessage(), $e);
        }

        log_message('info', 'scan model={model} stop={stop} in={in} out={out}', [
            'model' => $message->model, 'stop' => $message->stopReason,
            'in' => $message->usage->inputTokens ?? 0, 'out' => $message->usage->outputTokens ?? 0,
        ]);
        // Declined even after the fallback: nothing read.
        if ($message->stopReason === 'refusal') {
            return [];
        }
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $data = json_decode($block->text, true);

                return is_array($data) && is_array($data['fields'] ?? null) ? $data['fields'] : [];
            }
        }

        return [];
    }

    /** `{fields: {<field>: {value, confidence}}}`, every field present, values null when not on the label. */
    public static function schema(): array
    {
        $properties = [];
        foreach (self::FIELDS as $field => $type) {
            $value = $type === 'list'
                ? ['type' => ['array', 'null'], 'items' => ['type' => 'string']]
                : ['type' => [$type, 'null']];
            $properties[$field] = [
                'type'                 => 'object',
                'properties'           => ['value' => $value, 'confidence' => ['type' => 'number']],
                'required'             => ['value', 'confidence'],
                'additionalProperties' => false,
            ];
        }

        return [
            'type'                 => 'object',
            'properties'           => ['fields' => [
                'type' => 'object', 'properties' => $properties, 'required' => array_keys($properties), 'additionalProperties' => false,
            ]],
            'required'             => ['fields'],
            'additionalProperties' => false,
        ];
    }
}
