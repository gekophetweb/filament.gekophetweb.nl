<?php

namespace App\Support;

use App\Actions\AddSpool;
use App\Actions\DevicePairing;
use App\Actions\SearchCatalog;
use App\Enums\AccessRequestStatus;
use App\Enums\PrintRequestStatus;
use App\Enums\SpoolEventType;
use App\Enums\SpoolStatus;
use App\Enums\SuggestionStatus;
use App\Http\Controllers\Api\PrintRequestController;
use App\Http\Controllers\Api\SuggestionController;
use App\Http\Middleware\ThrottleAuthFailures;
use App\Livewire\Devices;
use App\Models\AccessRequest;
use App\Models\PrintRequest;
use App\Models\ShareGuest;
use App\Models\Suggestion;

/**
 * The public REST API reference as an OpenAPI 3.1 document. The docs page and
 * /docs/api/openapi.json are both built from spec(), so they always agree.
 * Limits, statuses and filters come from the code that enforces them.
 */
class ApiDocumentation
{
    public const TAGS = [
        'Connecting' => 'Get a token for a device.',
        'Account' => 'Who the token belongs to.',
        'Catalog' => 'Every filament the tracker knows about, with your own counts.',
        'Spools' => 'Your own spools. Spools are counted, not weighed.',
        'Print requests' => 'Requests to print something, sent through your share link, with their chat. Needs a token with `requests:read` / `requests:write`.',
        'Suggestions' => 'Ideas and feedback sent through your share link\'s suggestion box, with their conversation.',
        'Access requests' => 'People who signed in on your share link, are not on your requester list, and asked to be added.',
        'Share link (guests)' => 'For the people you give your share link to, from the Android app: sign in, ask for access, send print requests and suggestions. '
            .'Under `/share/{token}`, behind the same IP allow-list as the share page. A guest token only works on the link it was made for, and stops working when you make a new link.',
    ];

    /** @return array<string, mixed> */
    public function spec(): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => [
                'title' => config('app.name').' API',
                'version' => '1',
                'description' => 'Track Bambu Lab filament spools: browse the catalog and count the spools you have boxed or on the spool holder.',
            ],
            'servers' => [['url' => url('/api/v1')]],
            'security' => [['bearer' => []]],
            'tags' => collect(self::TAGS)->map(fn (string $description, string $name) => compact('name', 'description'))->values()->all(),
            'paths' => $this->paths(),
            'components' => [
                'securitySchemes' => [
                    'bearer' => [
                        'type' => 'http',
                        'scheme' => 'bearer',
                        'description' => 'A token from the Devices page, or from POST /pair. Read-only tokens have `spools:read` and `requests:read`; read-write tokens also have `spools:write` and `requests:write`. '
                            .'Tokens made before the request endpoints existed only have the `spools:` abilities.',
                    ],
                    'guestToken' => [
                        'type' => 'http',
                        'scheme' => 'bearer',
                        'description' => 'A guest token from POST /share/{token}/email-code/verify or /share/{token}/sso/exchange, with the single ability `share:guest`. '
                            .'It works only under `/share/{token}` for the link it was made for, for a year; owner endpoints answer 401 to it.',
                    ],
                ],
                'schemas' => $this->schemas(),
                'responses' => $this->errorResponses(),
            ],
        ];
    }

    /**
     * Operations in page order, with references resolved, for the docs page.
     *
     * @return array<string, list<array{id: string, method: string, path: string, summary: string, description: ?string, ability: ?string, public: bool, parameters: list<array<string, mixed>>, body: list<array{name: string, type: string, required: bool, description: string}>, responses: list<array{status: string, description: string, examples: list<array{label: string, value: mixed}>}>}>>
     */
    public function operationsByTag(): array
    {
        $spec = $this->spec();
        $grouped = array_fill_keys(array_keys(self::TAGS), []);

        foreach ($spec['paths'] as $path => $methods) {
            foreach ($methods as $method => $operation) {
                $bodySchema = $operation['requestBody']['content']['application/json']['schema']
                    ?? $operation['requestBody']['content']['multipart/form-data']['schema']
                    ?? ['properties' => []];

                $grouped[$operation['tags'][0]][] = [
                    'id' => $operation['operationId'],
                    'method' => strtoupper($method),
                    'path' => $path,
                    'summary' => $operation['summary'],
                    'description' => $operation['description'] ?? null,
                    'ability' => $operation['x-ability'] ?? null,
                    'public' => ($operation['security'] ?? null) === [],
                    'parameters' => $operation['parameters'] ?? [],
                    'body' => collect($bodySchema['properties'])->map(fn (array $field, string $name) => [
                        'name' => $name,
                        'type' => $this->typeLabel($field),
                        'required' => in_array($name, $bodySchema['required'] ?? [], true),
                        'description' => $field['description'] ?? '',
                    ])->values()->all(),
                    'responses' => collect($operation['responses'])->map(function (array $response, int|string $status) use ($spec) {
                        $response = $this->resolve($spec, $response);

                        $content = $response['content']['application/json'] ?? [];
                        $label = "Example {$status} response";

                        return [
                            'status' => (string) $status,
                            'description' => $response['description'],
                            'examples' => array_key_exists('example', $content)
                                ? [['label' => $label, 'value' => $content['example']]]
                                : collect($content['examples'] ?? [])->map(fn (array $example) => ['label' => "{$label}: {$example['summary']}", 'value' => $example['value']])->values()->all(),
                        ];
                    })->values()->all(),
                ];
            }
        }

        return $grouped;
    }

    /** "string", "integer", "boolean or null", "one of boxed, on_spool". */
    public function typeLabel(array $schema): string
    {
        if (isset($schema['enum'])) {
            return 'one of '.implode(', ', $schema['enum']);
        }

        $type = implode(' or ', (array) ($schema['type'] ?? 'string'));

        return isset($schema['format']) ? "{$type} ({$schema['format']})" : $type;
    }

    /** @return array<string, mixed> */
    private function paths(): array
    {
        $uuid = ['name' => 'uuid', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string', 'format' => 'uuid'], 'description' => 'The spool\'s `uuid`. Someone else\'s spool answers 404.'];
        $page = ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1], 'description' => 'Page number, from 1.'];
        $perPage = ['name' => 'per_page', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => SearchCatalog::MAX_PER_PAGE, 'default' => 50], 'description' => 'Items per page, at most '.SearchCatalog::MAX_PER_PAGE.'.'];
        $noteBody = $this->jsonBody(['note' => ['type' => ['string', 'null'], 'maxLength' => 255, 'description' => 'Optional note saved in the spool\'s history.']], optional: true);
        $spoolFields = [
            'is_refill' => ['type' => 'boolean', 'description' => 'A refill (no plastic spool) instead of a spool.'],
            'purchased_at' => ['type' => ['string', 'null'], 'format' => 'date', 'description' => 'Purchase date, `YYYY-MM-DD`.'],
        ];
        $spool = $this->ok('The spool.', 'Spool', $this->exampleSpool());

        return [
            '/pair' => [
                'post' => [
                    'tags' => ['Connecting'],
                    'operationId' => 'pairDevice',
                    'summary' => 'Trade a QR pairing code for a token',
                    'description' => 'On the Devices page, *Show QR code* shows a QR holding JSON: `{"type": "filament-spools-pairing", "api": "<base URL>", "code": "<code>", "expires_at": "<ISO 8601>"}`. '
                        .'Send its `code` here, without a token, to get a token for this device. A code works once, for '.(DevicePairing::TTL_SECONDS / 60).' minutes. '
                        .'The token is valid for '.DevicePairing::TOKEN_LIFETIME_DAYS.' days. A bad, used or expired code answers 401 and counts toward the failed-authentication block.',
                    'security' => [],
                    'requestBody' => $this->jsonBody([
                        'code' => ['type' => 'string', 'maxLength' => 100, 'description' => 'The `code` from the QR.'],
                        'device_name' => ['type' => ['string', 'null'], 'maxLength' => 60, 'description' => 'Name shown on the Devices page. Defaults to the name typed there.'],
                    ], required: ['code']),
                    'responses' => [
                        201 => $this->ok('The new token. Store it; it is not shown again.', 'PairedDevice', [
                            'data' => [
                                'token' => '7|kq3J1nVb0pXr8eLw2YtZ5aGc9hDf4sMu6iOyTlNe',
                                'token_type' => 'Bearer',
                                'abilities' => Devices::ABILITIES['write'],
                                'expires_at' => '2027-11-07T12:00:00+00:00',
                                'api' => url('/api/v1'),
                                'user' => ['name' => 'Alex', 'email' => 'alex@example.com'],
                            ],
                        ]),
                        401 => [
                            'description' => 'The code is invalid, already used or expired, or the account already has the maximum number of tokens.',
                            'content' => ['application/json' => [
                                'schema' => ['$ref' => '#/components/schemas/Error'],
                                'example' => ['message' => 'This pairing code is invalid, already used or expired. Show a new QR code.'],
                            ]],
                        ],
                        422 => ['$ref' => '#/components/responses/ValidationFailed'],
                        429 => ['$ref' => '#/components/responses/TooManyRequests'],
                    ],
                ],
            ],
            '/me' => [
                'get' => [
                    'tags' => ['Account'],
                    'operationId' => 'getMe',
                    'summary' => 'The token\'s user and abilities',
                    'description' => 'Handy to check that a token works and whether it can write.',
                    'responses' => [
                        200 => $this->ok('The user.', 'Me', ['data' => ['id' => 1, 'name' => 'Alex', 'email' => 'alex@example.com', 'abilities' => Devices::ABILITIES['write']]]),
                        401 => ['$ref' => '#/components/responses/Unauthenticated'],
                        429 => ['$ref' => '#/components/responses/TooManyRequests'],
                    ],
                ],
            ],
            '/catalog' => [
                'get' => [
                    'tags' => ['Catalog'],
                    'operationId' => 'listCatalog',
                    'summary' => 'Search the catalog',
                    'description' => 'Active products, ordered by article number. Each one carries your own `boxed_count`, `on_spool_count` and `owned_count`.',
                    'x-ability' => 'spools:read',
                    'parameters' => [
                        ['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'string', 'maxLength' => 100], 'description' => 'Part of the name or article number, any case.'],
                        ['name' => 'material', 'in' => 'query', 'schema' => ['type' => 'string', 'maxLength' => 50], 'description' => 'Exact material, such as `PLA` or `PETG`.'],
                        ['name' => 'brand', 'in' => 'query', 'schema' => ['type' => 'string', 'maxLength' => 50], 'description' => 'Exact brand, such as `Bambu Lab`.'],
                        ['name' => 'line', 'in' => 'query', 'schema' => ['type' => 'string', 'maxLength' => 50], 'description' => 'Exact product line, such as `PLA Basic`.'],
                        ['name' => 'color', 'in' => 'query', 'schema' => ['type' => 'string', 'maxLength' => 20], 'description' => 'Color family, such as `white` or `blue`.'],
                        ['name' => 'owned', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => SearchCatalog::OWNED_FILTERS], 'description' => '`1` owned, `0` not owned, `boxed`, `on_spool`, or `running_out` (on the holder with no boxed spool left).'],
                        ['name' => 'updated_since', 'in' => 'query', 'schema' => ['type' => 'string', 'format' => 'date-time'], 'description' => 'Only products changed after this moment.'],
                        $perPage,
                        $page,
                    ],
                    'responses' => [
                        200 => $this->ok('A page of products.', 'ProductPage', $this->examplePage([$this->exampleProduct()], '/catalog')),
                        401 => ['$ref' => '#/components/responses/Unauthenticated'],
                        403 => ['$ref' => '#/components/responses/MissingAbility'],
                        422 => ['$ref' => '#/components/responses/ValidationFailed'],
                        429 => ['$ref' => '#/components/responses/TooManyRequests'],
                    ],
                ],
            ],
            '/catalog/{id}' => [
                'get' => [
                    'tags' => ['Catalog'],
                    'operationId' => 'getProduct',
                    'summary' => 'One product',
                    'x-ability' => 'spools:read',
                    'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer'], 'description' => 'The product `id`.']],
                    'responses' => [
                        200 => $this->ok('The product.', 'Product', ['data' => $this->exampleProduct()]),
                        401 => ['$ref' => '#/components/responses/Unauthenticated'],
                        403 => ['$ref' => '#/components/responses/MissingAbility'],
                        404 => ['$ref' => '#/components/responses/NotFound'],
                        429 => ['$ref' => '#/components/responses/TooManyRequests'],
                    ],
                ],
            ],
            '/spools' => [
                'get' => [
                    'tags' => ['Spools'],
                    'operationId' => 'listSpools',
                    'summary' => 'List your spools',
                    'description' => 'Newest change first. With `updated_since` (sync mode) the list also holds removed spools, with `deleted_at` set, so an app can drop them.',
                    'x-ability' => 'spools:read',
                    'parameters' => [
                        ['name' => 'status', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => $this->values(SpoolStatus::cases())], 'description' => 'Only spools with this status.'],
                        ['name' => 'updated_since', 'in' => 'query', 'schema' => ['type' => 'string', 'format' => 'date-time'], 'description' => 'Only spools changed after this moment, removed ones included.'],
                        $perPage,
                        $page,
                    ],
                    'responses' => [
                        200 => $this->ok('A page of spools.', 'SpoolPage', $this->examplePage([$this->exampleSpool()['data']], '/spools')),
                        401 => ['$ref' => '#/components/responses/Unauthenticated'],
                        403 => ['$ref' => '#/components/responses/MissingAbility'],
                        422 => ['$ref' => '#/components/responses/ValidationFailed'],
                        429 => ['$ref' => '#/components/responses/TooManyRequests'],
                    ],
                ],
                'post' => [
                    'tags' => ['Spools'],
                    'operationId' => 'addSpool',
                    'summary' => 'Add one or more spools',
                    'description' => 'Boxed unless `status` says otherwise. Each spool is saved with an `added` event. '
                        .'Send `amount` to add several identical spools in one call (all or none); `data` is then a list of the new spools, also when `amount` is 1.',
                    'x-ability' => 'spools:write',
                    'requestBody' => $this->jsonBody([
                        'filament_product_id' => ['type' => 'integer', 'description' => 'The catalog product `id`.'],
                        'amount' => ['type' => 'integer', 'minimum' => 1, 'maximum' => AddSpool::MAX_AMOUNT, 'description' => 'How many identical spools to add, at most '.AddSpool::MAX_AMOUNT.'. Leave it out to add one and get a single spool back.'],
                        'status' => ['type' => 'string', 'enum' => $this->values(SpoolStatus::owned()), 'default' => SpoolStatus::Boxed->value, 'description' => 'Boxed, or already on the spool holder.'],
                        ...$spoolFields,
                    ], required: ['filament_product_id']),
                    'responses' => [
                        201 => [
                            'description' => 'The new spool, or with `amount` the list of new spools.',
                            'content' => ['application/json' => [
                                'schema' => ['oneOf' => [['$ref' => '#/components/schemas/Spool'], ['$ref' => '#/components/schemas/SpoolList']]],
                                'examples' => [
                                    'one' => ['summary' => 'Without amount', 'value' => $this->exampleSpool()],
                                    'several' => ['summary' => 'With "amount": 2', 'value' => ['data' => [$this->exampleSpool()['data'], [...$this->exampleSpool()['data'], 'uuid' => '4f0b2a7d-8e1c-4d6a-b3f5-7c9e1a2d3b4f']]]],
                                ],
                            ]],
                        ],
                        401 => ['$ref' => '#/components/responses/Unauthenticated'],
                        403 => ['$ref' => '#/components/responses/MissingAbility'],
                        422 => ['$ref' => '#/components/responses/ValidationFailed'],
                        429 => ['$ref' => '#/components/responses/TooManyRequests'],
                    ],
                ],
            ],
            '/spools/{uuid}' => [
                'get' => [
                    'tags' => ['Spools'],
                    'operationId' => 'getSpool',
                    'summary' => 'One spool',
                    'x-ability' => 'spools:read',
                    'parameters' => [$uuid],
                    'responses' => $this->spoolResponses($spool, write: false),
                ],
                'patch' => [
                    'tags' => ['Spools'],
                    'operationId' => 'updateSpool',
                    'summary' => 'Change a spool\'s details',
                    'description' => 'Send only the fields to change. The status changes through `/open`, `/used-up` and `DELETE`, so each one leaves an event.',
                    'x-ability' => 'spools:write',
                    'parameters' => [$uuid],
                    'requestBody' => $this->jsonBody($spoolFields),
                    'responses' => $this->spoolResponses($spool),
                ],
                'delete' => [
                    'tags' => ['Spools'],
                    'operationId' => 'removeSpool',
                    'summary' => 'Remove a spool without counting it as used',
                    'description' => 'For a mistake, or a spool sold or given away. The spool is kept with `deleted_at` set and shows up in sync mode.',
                    'x-ability' => 'spools:write',
                    'parameters' => [$uuid],
                    'requestBody' => $noteBody,
                    'responses' => [204 => ['description' => 'Removed. No body.']] + array_diff_key($this->spoolResponses($spool), [200 => true]),
                ],
            ],
            '/spools/{uuid}/open' => [
                'post' => [
                    'tags' => ['Spools'],
                    'operationId' => 'openSpool',
                    'summary' => 'Put a boxed spool on the spool holder',
                    'description' => 'Status `boxed` → `on_spool`, saved as an `opened` event. Any other status answers 422.',
                    'x-ability' => 'spools:write',
                    'parameters' => [$uuid],
                    'requestBody' => $noteBody,
                    'responses' => $this->spoolResponses($spool),
                ],
            ],
            '/spools/{uuid}/used-up' => [
                'post' => [
                    'tags' => ['Spools'],
                    'operationId' => 'markSpoolUsedUp',
                    'summary' => 'Mark a spool used up',
                    'description' => 'From `boxed` or `on_spool` to `used_up`, saved as a `used_up` event. Used-up spools count in the usage graphs.',
                    'x-ability' => 'spools:write',
                    'parameters' => [$uuid],
                    'requestBody' => $noteBody,
                    'responses' => $this->spoolResponses($spool),
                ],
            ],
            '/spools/{uuid}/events' => [
                'get' => [
                    'tags' => ['Spools'],
                    'operationId' => 'listSpoolEvents',
                    'summary' => 'A spool\'s history',
                    'description' => '100 events per page.',
                    'x-ability' => 'spools:read',
                    'parameters' => [$uuid, $page],
                    'responses' => $this->spoolResponses(
                        $this->ok('A page of events.', 'SpoolEventPage', $this->examplePage([
                            ['type' => SpoolEventType::Added->value, 'note' => null, 'created_at' => '2026-10-02T18:12:40+00:00'],
                            ['type' => SpoolEventType::Opened->value, 'note' => 'X1C AMS slot 2', 'created_at' => '2026-11-01T09:30:00+00:00'],
                        ], '/spools/{uuid}/events', 100)),
                        write: false,
                    ),
                ],
            ],
            ...$this->requestPaths($page),
            ...$this->guestPaths(),
        ];
    }

    /**
     * Print requests, suggestions and access requests.
     *
     * @param  array<string, mixed>  $page
     * @return array<string, mixed>
     */
    private function requestPaths(array $page): array
    {
        $requestUuid = ['name' => 'uuid', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string', 'format' => 'uuid'], 'description' => 'The print request\'s `uuid`. Someone else\'s answers 404.'];
        $suggestionUuid = ['name' => 'uuid', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string', 'format' => 'uuid'], 'description' => 'The suggestion\'s `uuid`. Someone else\'s answers 404.'];
        $accessId = ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer'], 'description' => 'The access request `id`. Someone else\'s answers 404.'];
        $perPage = fn (int $max) => ['name' => 'per_page', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => $max, 'default' => 50], 'description' => "Items per page, at most {$max}."];
        $folder = fn (string $toHandle) => ['name' => 'folder', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => PrintRequestController::FOLDERS, 'default' => 'all'], 'description' => "As in the inbox: `open` still to handle ({$toHandle}), `unread`, or `all`."];
        $read = ['type' => 'boolean', 'description' => '`true` marks it read, `false` unread again (it then counts in the `unread` folder).'];
        $printRequest = $this->ok('The print request with its chat.', 'PrintRequest', ['data' => $this->examplePrintRequest(withChat: true)]);
        $suggestion = $this->ok('The suggestion with its conversation.', 'Suggestion', ['data' => $this->exampleSuggestion(withMessages: true)]);
        $accessRequest = $this->ok('The access request.', 'AccessRequest', ['data' => $this->exampleAccessRequest()]);

        return [
            '/print-requests' => [
                'get' => [
                    'tags' => ['Print requests'],
                    'operationId' => 'listPrintRequests',
                    'summary' => 'List print requests',
                    'description' => 'Newest first, with `messages_count` but without the messages and files. Listing does not mark anything read.',
                    'x-ability' => 'requests:read',
                    'parameters' => [
                        $folder('`open` or `accepted`'),
                        ['name' => 'status', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => $this->values(PrintRequestStatus::cases())], 'description' => 'Only requests with this status.'],
                        $perPage(PrintRequestController::MAX_PER_PAGE),
                        $page,
                    ],
                    'responses' => [
                        200 => $this->ok('A page of print requests.', 'PrintRequestPage', $this->examplePage([$this->examplePrintRequest()], '/print-requests')),
                        401 => ['$ref' => '#/components/responses/Unauthenticated'],
                        403 => ['$ref' => '#/components/responses/MissingAbility'],
                        422 => ['$ref' => '#/components/responses/ValidationFailed'],
                        429 => ['$ref' => '#/components/responses/TooManyRequests'],
                    ],
                ],
            ],
            '/print-requests/{uuid}' => [
                'get' => [
                    'tags' => ['Print requests'],
                    'operationId' => 'getPrintRequest',
                    'summary' => 'One print request',
                    'description' => 'With the chat (`messages`), every file sent for it (`files`), and the estimated filament and cost when the current file is an STL (not for a ZIP). Does not mark it read; PATCH `read` does.',
                    'x-ability' => 'requests:read',
                    'parameters' => [$requestUuid],
                    'responses' => $this->spoolResponses($printRequest, write: false),
                ],
                'patch' => [
                    'tags' => ['Print requests'],
                    'operationId' => 'updatePrintRequest',
                    'summary' => 'Accept, decline, reply, or mark read',
                    'description' => 'Send only the fields to change. An empty `private_note` clears it. `reply` is from before the chat: a text that differs from your latest message is sent as a new one, '
                        .'an empty one does nothing. Use POST /print-requests/{uuid}/messages instead.',
                    'x-ability' => 'requests:write',
                    'parameters' => [$requestUuid],
                    'requestBody' => $this->jsonBody([
                        'status' => ['type' => 'string', 'enum' => $this->values(PrintRequestStatus::cases()), 'description' => '`accepted` or `declined` for a new request, `printed` once done, `open` to reopen.'],
                        'reply' => ['type' => ['string', 'null'], 'maxLength' => 2000, 'deprecated' => true, 'description' => 'Sent as a message in the chat.'],
                        'private_note' => ['type' => ['string', 'null'], 'maxLength' => 2000, 'description' => 'Only you see it.'],
                        'read' => $read,
                    ]),
                    'responses' => $this->spoolResponses($this->ok('The changed print request.', 'PrintRequestUpdated', [
                        'data' => [...$this->examplePrintRequest(withChat: true), 'status' => PrintRequestStatus::Accepted->value, 'reply' => 'Ready on Friday'],
                        'meta' => ['reply_emailed_to' => 'sam@example.com'],
                    ])),
                ],
                'delete' => [
                    'tags' => ['Print requests'],
                    'operationId' => 'deletePrintRequest',
                    'summary' => 'Delete a print request',
                    'description' => 'Deletes it with its chat and files for good. The requester no longer sees it either.',
                    'x-ability' => 'requests:write',
                    'parameters' => [$requestUuid],
                    'responses' => [204 => ['description' => 'Deleted. No body.']] + array_diff_key($this->spoolResponses($printRequest, write: false), [200 => true]),
                ],
            ],
            '/print-requests/{uuid}/stl' => [
                'get' => [
                    'tags' => ['Print requests'],
                    'operationId' => 'downloadPrintRequestStl',
                    'summary' => 'Download the STL or ZIP',
                    'description' => 'The current file as `application/octet-stream`, with its original name: the one it was sent with, or the last updated one. 404 when the request has no file.',
                    'x-ability' => 'requests:read',
                    'parameters' => [$requestUuid],
                    'responses' => [
                        200 => ['description' => 'The STL or ZIP file.', 'content' => ['application/octet-stream' => ['schema' => ['type' => 'string', 'format' => 'binary']]]],
                    ] + array_diff_key($this->spoolResponses($printRequest, write: false), [200 => true]),
                ],
            ],
            '/print-requests/{uuid}/files/{file}' => [
                'get' => [
                    'tags' => ['Print requests'],
                    'operationId' => 'downloadPrintRequestFile',
                    'summary' => 'Download any version of the file',
                    'description' => 'One of the `files` of the request, earlier versions included, as `application/octet-stream` with its original name.',
                    'x-ability' => 'requests:read',
                    'parameters' => [
                        $requestUuid,
                        ['name' => 'file', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer'], 'description' => 'The `id` in `files`.'],
                    ],
                    'responses' => [
                        200 => ['description' => 'The STL or ZIP file.', 'content' => ['application/octet-stream' => ['schema' => ['type' => 'string', 'format' => 'binary']]]],
                    ] + array_diff_key($this->spoolResponses($printRequest, write: false), [200 => true]),
                ],
            ],
            '/print-requests/{uuid}/messages' => [
                'post' => [
                    'tags' => ['Print requests'],
                    'operationId' => 'replyToPrintRequest',
                    'summary' => 'Write in the chat on a print request',
                    'description' => 'The requester sees it on the share link and gets it by email, unless they still have an unread message they were emailed about; `meta.emailed_to` is then null.',
                    'x-ability' => 'requests:write',
                    'parameters' => [$requestUuid],
                    'requestBody' => $this->jsonBody([
                        'body' => ['type' => 'string', 'maxLength' => PrintRequest::MAX_MESSAGE_LENGTH, 'description' => 'The message.'],
                    ], required: ['body']),
                    'responses' => [
                        201 => $this->ok('The new message.', 'PrintRequestMessageCreated', [
                            'data' => ['from_owner' => true, 'body' => 'Ready on Friday', 'file' => null, 'created_at' => '2026-11-13T15:00:00+00:00'],
                            'meta' => ['emailed_to' => 'sam@example.com'],
                        ]),
                    ] + array_diff_key($this->spoolResponses($printRequest), [200 => true]),
                ],
            ],
            '/suggestions' => [
                'get' => [
                    'tags' => ['Suggestions'],
                    'operationId' => 'listSuggestions',
                    'summary' => 'List suggestions',
                    'description' => 'Latest activity first, with `messages_count` but without the messages. Listing does not mark anything read.',
                    'x-ability' => 'requests:read',
                    'parameters' => [
                        $folder('`open` or `planned`'),
                        ['name' => 'status', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => $this->values(SuggestionStatus::cases())], 'description' => 'Only suggestions with this status.'],
                        $perPage(SuggestionController::MAX_PER_PAGE),
                        $page,
                    ],
                    'responses' => [
                        200 => $this->ok('A page of suggestions.', 'SuggestionPage', $this->examplePage([$this->exampleSuggestion()], '/suggestions')),
                        401 => ['$ref' => '#/components/responses/Unauthenticated'],
                        403 => ['$ref' => '#/components/responses/MissingAbility'],
                        422 => ['$ref' => '#/components/responses/ValidationFailed'],
                        429 => ['$ref' => '#/components/responses/TooManyRequests'],
                    ],
                ],
            ],
            '/suggestions/{uuid}' => [
                'get' => [
                    'tags' => ['Suggestions'],
                    'operationId' => 'getSuggestion',
                    'summary' => 'One suggestion with its conversation',
                    'description' => '`messages` holds your replies (`from_owner: true`) and the requester\'s answers, oldest first.',
                    'x-ability' => 'requests:read',
                    'parameters' => [$suggestionUuid],
                    'responses' => $this->spoolResponses($suggestion, write: false),
                ],
                'patch' => [
                    'tags' => ['Suggestions'],
                    'operationId' => 'updateSuggestion',
                    'summary' => 'Set the status, or mark read',
                    'x-ability' => 'requests:write',
                    'parameters' => [$suggestionUuid],
                    'requestBody' => $this->jsonBody([
                        'status' => ['type' => 'string', 'enum' => $this->values(SuggestionStatus::cases()), 'description' => 'The requester sees it on the share link.'],
                        'read' => $read,
                    ]),
                    'responses' => $this->spoolResponses($suggestion),
                ],
                'delete' => [
                    'tags' => ['Suggestions'],
                    'operationId' => 'deleteSuggestion',
                    'summary' => 'Delete a suggestion',
                    'description' => 'Deletes it and its conversation for good.',
                    'x-ability' => 'requests:write',
                    'parameters' => [$suggestionUuid],
                    'responses' => [204 => ['description' => 'Deleted. No body.']] + array_diff_key($this->spoolResponses($suggestion, write: false), [200 => true]),
                ],
            ],
            '/suggestions/{uuid}/messages' => [
                'post' => [
                    'tags' => ['Suggestions'],
                    'operationId' => 'replyToSuggestion',
                    'summary' => 'Reply to a suggestion',
                    'description' => 'Adds your reply to the conversation. The requester gets it by email, unless they still have an unread message they were emailed about; `meta.emailed_to` is then null.',
                    'x-ability' => 'requests:write',
                    'parameters' => [$suggestionUuid],
                    'requestBody' => $this->jsonBody([
                        'body' => ['type' => 'string', 'maxLength' => Suggestion::MAX_LENGTH, 'description' => 'The reply.'],
                    ], required: ['body']),
                    'responses' => [
                        201 => $this->ok('The new message.', 'SuggestionMessageCreated', [
                            'data' => ['from_owner' => true, 'body' => 'Good idea, I will print a few.', 'created_at' => '2026-11-13T15:00:00+00:00'],
                            'meta' => ['emailed_to' => 'sam@example.com'],
                        ]),
                    ] + array_diff_key($this->spoolResponses($suggestion), [200 => true]),
                ],
            ],
            '/access-requests' => [
                'get' => [
                    'tags' => ['Access requests'],
                    'operationId' => 'listAccessRequests',
                    'summary' => 'List access requests',
                    'description' => 'Oldest first, at most 200. Pending ones unless `status` says otherwise.',
                    'x-ability' => 'requests:read',
                    'parameters' => [
                        ['name' => 'status', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => $this->values(AccessRequestStatus::cases()), 'default' => AccessRequestStatus::Pending->value], 'description' => 'Which ones to list.'],
                    ],
                    'responses' => [
                        200 => $this->ok('The access requests.', 'AccessRequestList', ['data' => [$this->exampleAccessRequest()]]),
                        401 => ['$ref' => '#/components/responses/Unauthenticated'],
                        403 => ['$ref' => '#/components/responses/MissingAbility'],
                        422 => ['$ref' => '#/components/responses/ValidationFailed'],
                        429 => ['$ref' => '#/components/responses/TooManyRequests'],
                    ],
                ],
            ],
            '/access-requests/{id}/approve' => [
                'post' => [
                    'tags' => ['Access requests'],
                    'operationId' => 'approveAccessRequest',
                    'summary' => 'Approve an access request',
                    'description' => 'Adds the email to your requester list and emails the person that they can send requests now. One that was already handled answers 422.',
                    'x-ability' => 'requests:write',
                    'parameters' => [$accessId],
                    'responses' => $this->spoolResponses($this->ok('The approved access request.', 'AccessRequest', ['data' => [...$this->exampleAccessRequest(), 'status' => AccessRequestStatus::Approved->value]])),
                ],
            ],
            '/access-requests/{id}/decline' => [
                'post' => [
                    'tags' => ['Access requests'],
                    'operationId' => 'declineAccessRequest',
                    'summary' => 'Decline an access request',
                    'description' => 'Quietly: no email. The person sees on the share link that you do not take their requests. One that was already handled answers 422.',
                    'x-ability' => 'requests:write',
                    'parameters' => [$accessId],
                    'responses' => $this->spoolResponses($accessRequest),
                ],
            ],
        ];
    }

    /**
     * The share link for guests (the Android app): sign-in, access, print requests and suggestions.
     *
     * @return array<string, mixed>
     */
    private function guestPaths(): array
    {
        $tag = ['Share link (guests)'];
        $guest = [['guestToken' => []]];
        $token = ['name' => 'token', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9]{40}$'], 'description' => 'The share token from the share link. A link that does not exist or takes no requests answers 404.'];
        $uuid = fn (string $what) => ['name' => 'uuid', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string', 'format' => 'uuid'], 'description' => "The {$what}'s `uuid`. Someone else's answers 404."];
        $notAllowed = [
            'description' => 'The guest is not on the owner\'s requester list (any more). `access` says where they stand.',
            'content' => ['application/json' => [
                'schema' => ['$ref' => '#/components/schemas/GuestNotAllowed'],
                'example' => ['message' => 'Jaap does not take requests from robin@example.org.', 'access' => 'pending', 'access_requested_at' => '2026-11-13T08:45:00+00:00'],
            ]],
        ];
        $errors = fn (bool $allowedOnly = true, bool $validates = true) => array_filter([
            401 => ['$ref' => '#/components/responses/Unauthenticated'],
            403 => $allowedOnly ? $notAllowed : null,
            404 => ['$ref' => '#/components/responses/NotFound'],
            422 => $validates ? ['$ref' => '#/components/responses/ValidationFailed'] : null,
            429 => ['$ref' => '#/components/responses/TooManyRequests'],
        ]);
        $public = fn (bool $validates = true) => array_filter([
            404 => ['$ref' => '#/components/responses/NotFound'],
            422 => $validates ? ['$ref' => '#/components/responses/ValidationFailed'] : null,
            429 => ['$ref' => '#/components/responses/TooManyRequests'],
        ]);
        $me = ['name' => 'Sam', 'email' => 'sam@example.com', 'access' => 'allowed', 'access_requested_at' => null];
        $signedIn = $this->ok('Signed in. Store the token; it is not shown again.', 'GuestSignedIn', [
            'token' => '12|Gq8vN2bK0pXr8eLw2YtZ5aGc9hDf4sMu6iOyTlNe',
            'guest' => ['name' => 'Sam', 'email' => 'sam@example.com'],
            'access' => 'allowed',
        ]);
        $deleted = ['description' => 'Deleted. No body.'];
        $guestRequest = $this->exampleGuestPrintRequest();
        $guestSuggestion = $this->exampleGuestSuggestion();
        $operation = fn (string $id, string $summary, string $description, array $responses, array $extra = []) => [
            'tags' => $tag,
            'operationId' => $id,
            'summary' => $summary,
            'description' => $description,
            'security' => $guest,
            'x-ability' => ShareGuest::ABILITY,
            'parameters' => [$token],
            'responses' => $responses,
            ...$extra,
        ];
        $publicOperation = fn (string $id, string $summary, string $description, array $responses, array $extra = []) => [
            ...array_diff_key($operation($id, $summary, $description, $responses, $extra), ['x-ability' => true]),
            'security' => [],
        ];

        return [
            '/share/{token}' => [
                'get' => $publicOperation('guestGetLink', 'About the share link', 'Whose link it is, the limits of the forms, and the settings to estimate an STL\'s filament before uploading it. No token needed.', [
                    200 => $this->ok('The share link.', 'ShareLink', ['data' => [
                        'owner_name' => 'Jaap',
                        'limits' => ['max_colors' => PrintRequest::MAX_COLORS, 'max_upload_mb' => 50, 'notes_max' => 2000, 'suggestion_max' => Suggestion::MAX_LENGTH,
                            'access_message_max' => AccessRequest::MAX_MESSAGE_LENGTH, 'code_length' => RequesterCode::LENGTH, 'code_minutes' => RequesterCode::MINUTES],
                        'estimate' => ['fill_low' => FilamentEstimate::FILL_LOW, 'fill_high' => FilamentEstimate::FILL_HIGH, 'density' => FilamentEstimate::densityOf('PLA'),
                            'material' => 'PLA', 'spool_price' => 18.0, 'spool_grams' => FilamentEstimate::SPOOL_GRAMS, 'currency' => 'EUR'],
                        'sso' => true,
                    ]]),
                ] + $public(validates: false)),
            ],
            '/share/{token}/email-code' => [
                'post' => $publicOperation('guestSendEmailCode', 'Email a sign-in code', 'A '.RequesterCode::LENGTH.'-digit code is mailed only when the owner takes requests from this email, but the answer is the same either way, '
                    .'so the list cannot be probed. Send the `challenge` back with the code. Someone not on the list signs in with SSO instead.', [
                        202 => $this->ok('A code is on its way, if the email is allowed.', 'EmailCodeChallenge', ['challenge' => 'b7Xc1qP9dLm2Zr4Kt8Vw0Ys6Ne3Ua5Hj7Gf1Do9', 'expires_at' => '2026-11-13T15:15:00+00:00']),
                    ] + $public(), ['requestBody' => $this->jsonBody([
                        'name' => ['type' => 'string', 'maxLength' => 100, 'description' => 'Shown to the owner with requests.'],
                        'email' => ['type' => 'string', 'format' => 'email', 'maxLength' => 255],
                    ], required: ['name', 'email'])]),
            ],
            '/share/{token}/email-code/verify' => [
                'post' => $publicOperation('guestVerifyEmailCode', 'Trade the code for a guest token', 'The code works for '.RequesterCode::MINUTES.' minutes and '.RequesterCode::MAX_ATTEMPTS.' tries; a wrong or expired code answers 422 on `code`.', [
                    201 => $signedIn,
                ] + $public(), ['requestBody' => $this->jsonBody([
                    'challenge' => ['type' => 'string', 'description' => 'From POST /share/{token}/email-code.'],
                    'code' => ['type' => 'string', 'description' => 'The code from the email.'],
                    'device_name' => ['type' => 'string', 'maxLength' => 60],
                ], required: ['challenge', 'code', 'device_name'])]),
            ],
            '/share/{token}/sso/exchange' => [
                'post' => $publicOperation('guestExchangeSsoCode', 'Trade an SSO sign-in for a guest token', 'Uses PKCE (RFC 7636, S256): make a random `code_verifier` (43–128 characters) and open `/share/{token}/sign-in?app=1&code_challenge=<base64url(SHA-256(code_verifier)), no padding>` in a browser tab. '
                    .'After signing in it redirects to `'.config('access.app_scheme').'://share-sign-in?code=<code>` (or `?error=failed`, `?error=no_verified_email`, or `?error=invalid_request` without a valid challenge). '
                    .'Send that code here with the `code_verifier`: it works once, for '.GuestExchangeCode::MINUTES.' minutes, and a wrong verifier uses it up. '
                    .'Works for people not on the list too, so they can ask for access.', [
                        201 => $signedIn,
                    ] + $public(), ['requestBody' => $this->jsonBody([
                        'code' => ['type' => 'string', 'description' => 'The `code` from the redirect into the app.'],
                        'code_verifier' => ['type' => 'string', 'minLength' => 43, 'maxLength' => 128, 'description' => 'The secret whose SHA-256 was sent as `code_challenge`.'],
                        'device_name' => ['type' => 'string', 'maxLength' => 60],
                    ], required: ['code', 'code_verifier', 'device_name'])]),
            ],
            '/share/{token}/me' => [
                'get' => $operation('guestGetMe', 'Who is signed in, and their access', '`access` is `allowed`, `pending` (asked, waiting), `declined` (the owner answered) or `none`. Works for guests not on the list.', [
                    200 => $this->ok('The guest.', 'GuestMe', ['data' => $me]),
                ] + $errors(allowedOnly: false, validates: false)),
            ],
            '/share/{token}/session' => [
                'delete' => $operation('guestSignOut', 'Sign out', 'Deletes the token the call was made with. The guest\'s other devices stay signed in.', [
                    204 => $deleted,
                ] + $errors(allowedOnly: false, validates: false)),
            ],
            '/share/{token}/access-request' => [
                'post' => $operation('guestRequestAccess', 'Ask the owner for access', 'One request per email, as on the share page: 201 when made now, 200 when one already existed (pending or answered). 422 when already allowed. The owner gets an email.', [
                    201 => $this->ok('Asked. The guest, now pending.', 'GuestMe', ['data' => [...$me, 'name' => 'Robin', 'email' => 'robin@example.org', 'access' => 'pending', 'access_requested_at' => '2026-11-13T08:45:00+00:00']]),
                    200 => ['description' => 'Already asked before. Same body as 201.'],
                ] + $errors(allowedOnly: false), ['requestBody' => $this->jsonBody([
                    'message' => ['type' => ['string', 'null'], 'maxLength' => AccessRequest::MAX_MESSAGE_LENGTH, 'description' => 'Who you are, what you would like printed.'],
                ], optional: true)]),
            ],
            '/share/{token}/colors' => [
                'get' => $operation('guestListColors', 'Colours to pick from', 'The owner\'s filaments that are in stock, with how many spools of each. No prices, and no support filament.', [
                    200 => $this->ok('The colours.', 'GuestColorList', ['data' => [['id' => 1, 'article_name' => 'Jade White', 'article_number' => '10100', 'material' => 'PLA', 'color_hex' => '#FFFFFF', 'color_hex_2' => null, 'in_stock' => 3]]]),
                ] + $errors(validates: false)),
            ],
            '/share/{token}/print-requests' => [
                'get' => $operation('guestListPrintRequests', 'Your print requests', 'The guest\'s own requests on this link, newest first, at most 50, each with its status and chat, oldest message first. Marks the chats read.', [
                    200 => $this->ok('The requests.', 'GuestPrintRequestList', ['data' => [$guestRequest]]),
                ] + $errors(validates: false)),
                'post' => $operation('guestSendPrintRequest', 'Send a print request', 'As `multipart/form-data`. A file (STL or ZIP) or a link is required. Your name and verified email go with it; the owner gets an email.', [
                    201 => $this->ok('The new request.', 'GuestPrintRequest', ['data' => [...$guestRequest, 'reply' => null, 'messages' => [], 'status' => PrintRequestStatus::Open->value]]),
                ] + $errors(), ['requestBody' => [
                    'required' => true,
                    'content' => ['multipart/form-data' => ['schema' => ['type' => 'object', 'properties' => [
                        'stl' => ['type' => 'string', 'format' => 'binary', 'description' => 'The STL file, or a ZIP with the models, at most `limits.max_upload_mb` MB. Required without `model_url`.'],
                        'model_url' => ['type' => 'string', 'maxLength' => 2048, 'description' => 'Link to the model (http or https). Required without `stl`.'],
                        'colors[]' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Up to '.PrintRequest::MAX_COLORS.' ids from GET /share/{token}/colors, in order of preference.'],
                        'notes' => ['type' => 'string', 'maxLength' => 2000],
                    ]]]],
                ]]),
            ],
            '/share/{token}/print-requests/{uuid}' => [
                'delete' => [...$operation('guestDeletePrintRequest', 'Delete one of your print requests', 'Deletes it with its chat and files; the owner no longer sees it.', [
                    204 => $deleted,
                ] + $errors(validates: false)), 'parameters' => [$token, $uuid('print request')]],
            ],
            '/share/{token}/print-requests/{uuid}/messages' => [
                'post' => [...$operation('guestAnswerPrintRequest', 'Write in the chat, or send an updated file', 'Only on your own requests. As JSON, or as `multipart/form-data` with a file, which becomes the one to print. '
                    .'A message, a file, or both. The owner gets an email, unless they still have an unread message they were emailed about.', [
                        201 => $this->ok('Your message.', 'GuestPrintRequestMessage', ['data' => ['from_owner' => false, 'body' => 'This one is a bit taller.', 'file' => ['id' => 8, 'name' => 'benchy-v2.stl', 'size' => 1_302_084], 'created_at' => '2026-11-13T15:00:00+00:00']]),
                    ] + $errors(), ['requestBody' => [
                        'required' => true,
                        'content' => ['multipart/form-data' => ['schema' => ['type' => 'object', 'properties' => [
                            'body' => ['type' => 'string', 'maxLength' => PrintRequest::MAX_MESSAGE_LENGTH, 'description' => 'Required without `stl`.'],
                            'stl' => ['type' => 'string', 'format' => 'binary', 'description' => 'An updated STL or ZIP file, at most `limits.max_upload_mb` MB.'],
                        ]]]],
                    ]]), 'parameters' => [$token, $uuid('print request')]],
            ],
            '/share/{token}/suggestions' => [
                'get' => $operation('guestListSuggestions', 'Your suggestions', 'The guest\'s own suggestions on this link, latest activity first, at most 50, each with its conversation, oldest message first. Marks the conversations read.', [
                    200 => $this->ok('The suggestions.', 'GuestSuggestionList', ['data' => [$guestSuggestion]]),
                ] + $errors(validates: false)),
                'post' => $operation('guestSendSuggestion', 'Send a suggestion', 'An idea or feedback for the owner, who gets an email.', [
                    201 => $this->ok('The new suggestion.', 'GuestSuggestion', ['data' => [...$guestSuggestion, 'status' => SuggestionStatus::Open->value, 'messages' => []]]),
                ] + $errors(), ['requestBody' => $this->jsonBody([
                    'body' => ['type' => 'string', 'maxLength' => Suggestion::MAX_LENGTH],
                ], required: ['body'])]),
            ],
            '/share/{token}/suggestions/{uuid}' => [
                'delete' => [...$operation('guestDeleteSuggestion', 'Delete one of your suggestions', 'Deletes it with its conversation; the owner no longer sees it.', [
                    204 => $deleted,
                ] + $errors(validates: false)), 'parameters' => [$token, $uuid('suggestion')]],
            ],
            '/share/{token}/suggestions/{uuid}/messages' => [
                'post' => [...$operation('guestAnswerSuggestion', 'Answer in a suggestion\'s conversation', 'Only on your own suggestions. The owner gets an email.', [
                    201 => $this->ok('Your answer.', 'GuestSuggestionMessage', ['data' => ['from_owner' => false, 'body' => 'Thanks!', 'created_at' => '2026-11-13T15:00:00+00:00']]),
                ] + $errors(), ['requestBody' => $this->jsonBody([
                    'body' => ['type' => 'string', 'maxLength' => Suggestion::MAX_LENGTH],
                ], required: ['body'])]), 'parameters' => [$token, $uuid('suggestion')]],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function schemas(): array
    {
        $nullable = fn (string $type, string $description, array $extra = []) => ['type' => [$type, 'null'], 'description' => $description] + $extra;
        $pageOf = fn (string $item) => [
            'type' => 'object',
            'properties' => [
                'data' => ['type' => 'array', 'items' => ['$ref' => "#/components/schemas/{$item}"]],
                'links' => ['$ref' => '#/components/schemas/PageLinks'],
                'meta' => ['$ref' => '#/components/schemas/PageMeta'],
            ],
        ];
        $wrap = fn (string $item) => ['type' => 'object', 'properties' => ['data' => ['$ref' => "#/components/schemas/{$item}"]]];

        return [
            'ProductData' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer'],
                    'brand' => $nullable('string', 'Brand name.'),
                    'material' => $nullable('string', 'Material, such as PLA.'),
                    'line' => $nullable('string', 'Product line, such as PLA Basic.'),
                    'article_name' => ['type' => 'string', 'description' => 'Color name.'],
                    'article_number' => ['type' => 'string', 'description' => 'Bambu Lab article number.'],
                    'color_hex' => $nullable('string', 'Main color, `#RRGGBB`.'),
                    'color_hex_2' => $nullable('string', 'Second color of dual-color filament.'),
                    'color_family' => $nullable('string', 'Broad color group used by the `color` filter.'),
                    'diameter' => $nullable('number', 'Millimetres.'),
                    'nominal_weight' => $nullable('integer', 'Grams of filament on a full spool.'),
                    'has_refill' => ['type' => 'boolean', 'description' => 'Sold as a refill too.'],
                    'product_url' => $nullable('string', 'Product page, when known.'),
                    'buy_url' => $nullable('string', 'Product page, or a search in the configured Bambu Lab store.'),
                    'boxed_count' => ['type' => 'integer', 'description' => 'Your boxed spools. Not inside a spool\'s `product`.'],
                    'on_spool_count' => ['type' => 'integer', 'description' => 'Your spools on the holder. Not inside a spool\'s `product`.'],
                    'owned_count' => ['type' => 'integer', 'description' => 'Both together. Not inside a spool\'s `product`.'],
                    'updated_at' => ['type' => 'string', 'format' => 'date-time'],
                ],
            ],
            'SpoolData' => [
                'type' => 'object',
                'properties' => [
                    'uuid' => ['type' => 'string', 'format' => 'uuid'],
                    'product' => ['$ref' => '#/components/schemas/ProductData'],
                    'status' => ['type' => 'string', 'enum' => $this->values(SpoolStatus::cases())],
                    'is_refill' => ['type' => 'boolean'],
                    'purchased_at' => $nullable('string', 'Purchase date.', ['format' => 'date']),
                    'created_at' => ['type' => 'string', 'format' => 'date-time'],
                    'updated_at' => ['type' => 'string', 'format' => 'date-time'],
                    'deleted_at' => $nullable('string', 'Set when removed.', ['format' => 'date-time']),
                ],
            ],
            'SpoolEventData' => [
                'type' => 'object',
                'properties' => [
                    'type' => ['type' => 'string', 'enum' => $this->values(SpoolEventType::cases())],
                    'note' => $nullable('string', 'Note given with the change. Older `moved` events hold the location the spool moved to.'),
                    'created_at' => ['type' => 'string', 'format' => 'date-time'],
                ],
            ],
            'PrintRequestData' => [
                'type' => 'object',
                'properties' => [
                    'uuid' => ['type' => 'string', 'format' => 'uuid'],
                    'status' => ['type' => 'string', 'enum' => $this->values(PrintRequestStatus::cases())],
                    'requester_name' => ['type' => 'string'],
                    'requester_email' => $nullable('string', 'The requester\'s verified sign-in email.'),
                    'model_url' => $nullable('string', 'Link to the model, when given.'),
                    'stl' => ['type' => ['object', 'null'], 'description' => 'The uploaded STL or ZIP, or null with only a link. A ZIP has no dimensions or volume.', 'properties' => [
                        'name' => ['type' => 'string', 'description' => 'Original file name.'],
                        'size' => ['type' => 'integer', 'description' => 'Bytes.'],
                        'dimensions' => ['type' => ['array', 'null'], 'items' => ['type' => 'number'], 'description' => 'Width, depth and height in millimetres.'],
                        'volume' => $nullable('number', 'Cubic millimetres.'),
                        'download_url' => ['type' => 'string', 'description' => 'GET it with the same token.'],
                    ]],
                    'estimate' => ['type' => ['object', 'null'], 'description' => 'Rough filament estimate from the STL, without supports. Null without a measured STL.', 'properties' => [
                        'grams_low' => ['type' => 'integer'],
                        'grams_high' => ['type' => 'integer'],
                        'label' => ['type' => 'string', 'description' => 'For example `≈ 24–40 g of PLA`.'],
                        'price_label' => ['type' => 'string', 'description' => 'Filament cost at the configured spool price, for example `≈ €0.43–0.72`.'],
                        'looks_mis_scaled' => ['type' => 'boolean', 'description' => 'The size suggests the STL is not in millimetres.'],
                    ]],
                    'colors' => ['type' => 'array', 'description' => 'Filaments the requester picked, in their order.', 'items' => ['type' => 'object', 'properties' => [
                        'id' => ['type' => 'integer', 'description' => 'The catalog product `id`.'],
                        'article_name' => ['type' => 'string'],
                        'article_number' => ['type' => 'string'],
                        'material' => $nullable('string', 'Material, such as PLA.'),
                        'color_hex' => $nullable('string', '`#RRGGBB`.'),
                    ]]],
                    'notes' => $nullable('string', 'The requester\'s notes.'),
                    'reply' => [...$nullable('string', 'Your latest message in the chat. Use `messages`.'), 'deprecated' => true],
                    'messages_count' => ['type' => 'integer'],
                    'messages' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/PrintRequestMessageData'], 'description' => 'The chat after `notes`, oldest first. Only on a single request.'],
                    'files' => ['type' => 'array', 'description' => 'Every file sent for the request, oldest first; the last one is `stl`. Only on a single request.', 'items' => ['type' => 'object', 'properties' => [
                        'id' => ['type' => 'integer'],
                        'name' => $nullable('string', 'Original file name.'),
                        'size' => $nullable('integer', 'Bytes.'),
                        'download_url' => ['type' => 'string', 'description' => 'GET it with the same token.'],
                        'created_at' => ['type' => 'string', 'format' => 'date-time'],
                    ]]],
                    'private_note' => $nullable('string', 'Your note, only for you.'),
                    'read_at' => $nullable('string', 'When you read it; null while unread.', ['format' => 'date-time']),
                    'created_at' => ['type' => 'string', 'format' => 'date-time'],
                    'updated_at' => ['type' => 'string', 'format' => 'date-time'],
                ],
            ],
            'PrintRequestMessageData' => [
                'type' => 'object',
                'properties' => [
                    'from_owner' => ['type' => 'boolean', 'description' => '`true` for the owner\'s messages, `false` for the requester\'s.'],
                    'body' => $nullable('string', 'Null when only a file was sent.'),
                    'file' => ['type' => ['object', 'null'], 'description' => 'The updated file sent with it: `id`, `name` and `size` (bytes).'],
                    'created_at' => ['type' => 'string', 'format' => 'date-time'],
                ],
            ],
            'SuggestionMessageData' => [
                'type' => 'object',
                'properties' => [
                    'from_owner' => ['type' => 'boolean', 'description' => '`true` for your replies, `false` for the requester\'s answers.'],
                    'body' => ['type' => 'string'],
                    'created_at' => ['type' => 'string', 'format' => 'date-time'],
                ],
            ],
            'SuggestionData' => [
                'type' => 'object',
                'properties' => [
                    'uuid' => ['type' => 'string', 'format' => 'uuid'],
                    'status' => ['type' => 'string', 'enum' => $this->values(SuggestionStatus::cases())],
                    'requester_name' => ['type' => 'string'],
                    'requester_email' => ['type' => 'string', 'description' => 'The requester\'s verified sign-in email.'],
                    'body' => ['type' => 'string', 'description' => 'The suggestion itself.'],
                    'messages_count' => ['type' => 'integer'],
                    'messages' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/SuggestionMessageData'], 'description' => 'Only on a single suggestion.'],
                    'read_at' => $nullable('string', 'When you read it; null while unread. An answer from the requester makes it unread again.', ['format' => 'date-time']),
                    'created_at' => ['type' => 'string', 'format' => 'date-time'],
                    'updated_at' => ['type' => 'string', 'format' => 'date-time', 'description' => 'Last activity, new messages included.'],
                ],
            ],
            'AccessRequestData' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer'],
                    'status' => ['type' => 'string', 'enum' => $this->values(AccessRequestStatus::cases())],
                    'name' => ['type' => 'string'],
                    'email' => ['type' => 'string', 'description' => 'Their verified sign-in email.'],
                    'message' => $nullable('string', 'What they wrote with the request.'),
                    'created_at' => ['type' => 'string', 'format' => 'date-time'],
                    'updated_at' => ['type' => 'string', 'format' => 'date-time'],
                ],
            ],
            'PrintRequest' => $wrap('PrintRequestData'),
            'PrintRequestPage' => $pageOf('PrintRequestData'),
            'PrintRequestUpdated' => ['type' => 'object', 'properties' => [
                'data' => ['$ref' => '#/components/schemas/PrintRequestData'],
                'meta' => ['type' => 'object', 'properties' => ['reply_emailed_to' => ['type' => ['string', 'null'], 'description' => 'Where the reply was emailed; null when no email went out.']]],
            ]],
            'Suggestion' => $wrap('SuggestionData'),
            'SuggestionPage' => $pageOf('SuggestionData'),
            'SuggestionMessageCreated' => ['type' => 'object', 'properties' => [
                'data' => ['$ref' => '#/components/schemas/SuggestionMessageData'],
                'meta' => ['type' => 'object', 'properties' => ['emailed_to' => ['type' => ['string', 'null']]]],
            ]],
            'PrintRequestMessageCreated' => ['type' => 'object', 'properties' => [
                'data' => ['$ref' => '#/components/schemas/PrintRequestMessageData'],
                'meta' => ['type' => 'object', 'properties' => ['emailed_to' => ['type' => ['string', 'null']]]],
            ]],
            'AccessRequest' => $wrap('AccessRequestData'),
            'AccessRequestList' => ['type' => 'object', 'properties' => ['data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/AccessRequestData']]]],
            'Product' => $wrap('ProductData'),
            'Spool' => $wrap('SpoolData'),
            'SpoolList' => ['type' => 'object', 'properties' => ['data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/SpoolData']]]],
            'ProductPage' => $pageOf('ProductData'),
            'SpoolPage' => $pageOf('SpoolData'),
            'SpoolEventPage' => $pageOf('SpoolEventData'),
            'Me' => ['type' => 'object', 'properties' => ['data' => ['type' => 'object', 'properties' => [
                'id' => ['type' => 'integer'],
                'name' => ['type' => 'string'],
                'email' => ['type' => 'string'],
                'abilities' => ['type' => 'array', 'items' => ['type' => 'string']],
            ]]]],
            'PairedDevice' => ['type' => 'object', 'properties' => ['data' => ['type' => 'object', 'properties' => [
                'token' => ['type' => 'string', 'description' => 'Send as `Authorization: Bearer <token>`.'],
                'token_type' => ['type' => 'string', 'const' => 'Bearer'],
                'abilities' => ['type' => 'array', 'items' => ['type' => 'string']],
                'expires_at' => ['type' => 'string', 'format' => 'date-time'],
                'api' => ['type' => 'string', 'description' => 'Base URL of this API.'],
                'user' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'email' => ['type' => 'string']]],
            ]]]],
            'PageLinks' => ['type' => 'object', 'properties' => [
                'first' => ['type' => ['string', 'null']],
                'last' => ['type' => ['string', 'null']],
                'prev' => ['type' => ['string', 'null']],
                'next' => ['type' => ['string', 'null'], 'description' => 'Null on the last page.'],
            ]],
            'PageMeta' => ['type' => 'object', 'properties' => [
                'current_page' => ['type' => 'integer'],
                'last_page' => ['type' => 'integer'],
                'per_page' => ['type' => 'integer'],
                'total' => ['type' => 'integer'],
                'from' => ['type' => ['integer', 'null']],
                'to' => ['type' => ['integer', 'null']],
                'path' => ['type' => 'string'],
            ]],
            ...$this->guestSchemas($wrap, $nullable),
            'Error' => ['type' => 'object', 'properties' => ['message' => ['type' => 'string']]],
            'ValidationError' => ['type' => 'object', 'properties' => [
                'message' => ['type' => 'string'],
                'errors' => ['type' => 'object', 'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']]],
            ]],
        ];
    }

    /**
     * Schemas of the guest share API.
     *
     * @param  \Closure(string): array<string, mixed>  $wrap
     * @param  \Closure(string, string, array<string, mixed>=): array<string, mixed>  $nullable
     * @return array<string, mixed>
     */
    private function guestSchemas(\Closure $wrap, \Closure $nullable): array
    {
        $listOf = fn (string $item) => ['type' => 'object', 'properties' => ['data' => ['type' => 'array', 'items' => ['$ref' => "#/components/schemas/{$item}"]]]];
        $access = ['type' => 'string', 'enum' => ['allowed', 'pending', 'declined', 'none']];

        return [
            'ShareLink' => ['type' => 'object', 'properties' => ['data' => ['type' => 'object', 'properties' => [
                'owner_name' => ['type' => 'string'],
                'limits' => ['type' => 'object', 'description' => 'Form limits: `max_colors`, `max_upload_mb`, `notes_max`, `suggestion_max`, `access_message_max`, `code_length`, `code_minutes`.', 'additionalProperties' => ['type' => 'integer']],
                'estimate' => ['type' => 'object', 'description' => 'Estimate an STL as the share page does: solid volume (cm³) × `density` × `fill_low`…`fill_high` grams, cost `spool_price` per `spool_grams`, in `currency`.', 'properties' => [
                    'fill_low' => ['type' => 'number'], 'fill_high' => ['type' => 'number'], 'density' => ['type' => 'number', 'description' => 'g/cm³.'],
                    'material' => ['type' => 'string'], 'spool_price' => ['type' => 'number'], 'spool_grams' => ['type' => 'integer'], 'currency' => ['type' => 'string'],
                ]],
                'sso' => ['type' => 'boolean', 'description' => 'Whether SSO sign-in is available.'],
            ]]]],
            'EmailCodeChallenge' => ['type' => 'object', 'properties' => [
                'challenge' => ['type' => 'string', 'description' => 'Send it back with the code.'],
                'expires_at' => ['type' => 'string', 'format' => 'date-time'],
            ]],
            'GuestSignedIn' => ['type' => 'object', 'properties' => [
                'token' => ['type' => 'string', 'description' => 'Send as `Authorization: Bearer <token>` on this link\'s guest endpoints.'],
                'guest' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'email' => ['type' => 'string']]],
                'access' => $access,
            ]],
            'GuestMeData' => ['type' => 'object', 'properties' => [
                'name' => ['type' => 'string'],
                'email' => ['type' => 'string', 'description' => 'The verified email the guest signed in with.'],
                'access' => $access,
                'access_requested_at' => $nullable('string', 'When the guest asked for access, if they did.', ['format' => 'date-time']),
            ]],
            'GuestMe' => $wrap('GuestMeData'),
            'GuestNotAllowed' => ['type' => 'object', 'properties' => [
                'message' => ['type' => 'string'],
                'access' => $access,
                'access_requested_at' => $nullable('string', 'When the guest asked for access, if they did.', ['format' => 'date-time']),
            ]],
            'GuestColorData' => ['type' => 'object', 'properties' => [
                'id' => ['type' => 'integer'],
                'article_name' => ['type' => 'string'],
                'article_number' => ['type' => 'string'],
                'material' => $nullable('string', 'Material, such as PLA.'),
                'color_hex' => $nullable('string', '`#RRGGBB`.'),
                'color_hex_2' => $nullable('string', 'Second colour of dual-colour filament.'),
                'in_stock' => ['type' => 'integer', 'description' => 'Spools the owner has, boxed and on spool together. Only in GET /share/{token}/colors.'],
            ]],
            'GuestColorList' => $listOf('GuestColorData'),
            'GuestPrintRequestData' => ['type' => 'object', 'description' => 'As PrintRequestData, without the requester, the private note, the read state and the file download.', 'properties' => [
                'uuid' => ['type' => 'string', 'format' => 'uuid'],
                'status' => ['type' => 'string', 'enum' => $this->values(PrintRequestStatus::cases())],
                'model_url' => $nullable('string', 'Link to the model, when given.'),
                'stl' => ['type' => ['object', 'null'], 'description' => '`name`, `size` (bytes), `dimensions` (mm) and `volume` (mm³) of the uploaded STL; the last two are null for a ZIP.'],
                'estimate' => ['type' => ['object', 'null'], 'description' => 'As in PrintRequestData.'],
                'colors' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/GuestColorData']],
                'notes' => $nullable('string', 'Your notes.'),
                'reply' => [...$nullable('string', 'The owner\'s latest message. Use `messages`.'), 'deprecated' => true],
                'messages' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/PrintRequestMessageData'], 'description' => 'The chat after `notes`, oldest first.'],
                'created_at' => ['type' => 'string', 'format' => 'date-time'],
                'updated_at' => ['type' => 'string', 'format' => 'date-time'],
            ]],
            'GuestPrintRequest' => $wrap('GuestPrintRequestData'),
            'GuestPrintRequestMessage' => $wrap('PrintRequestMessageData'),
            'GuestPrintRequestList' => $listOf('GuestPrintRequestData'),
            'GuestSuggestionData' => ['type' => 'object', 'properties' => [
                'uuid' => ['type' => 'string', 'format' => 'uuid'],
                'status' => ['type' => 'string', 'enum' => $this->values(SuggestionStatus::cases())],
                'body' => ['type' => 'string'],
                'messages' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/SuggestionMessageData'], 'description' => 'The owner\'s replies (`from_owner: true`) and your answers, oldest first.'],
                'created_at' => ['type' => 'string', 'format' => 'date-time'],
                'updated_at' => ['type' => 'string', 'format' => 'date-time'],
            ]],
            'GuestSuggestion' => $wrap('GuestSuggestionData'),
            'GuestSuggestionList' => $listOf('GuestSuggestionData'),
            'GuestSuggestionMessage' => $wrap('SuggestionMessageData'),
        ];
    }

    /** @return array<string, mixed> */
    private function exampleGuestPrintRequest(): array
    {
        $example = $this->examplePrintRequest(withChat: true);

        return [
            ...array_diff_key($example, array_flip(['requester_name', 'requester_email', 'private_note', 'read_at', 'messages_count', 'files'])),
            'status' => PrintRequestStatus::Accepted->value,
            'reply' => 'Ready on Friday',
            'stl' => array_diff_key($example['stl'], ['download_url' => true]),
        ];
    }

    /** @return array<string, mixed> */
    private function exampleGuestSuggestion(): array
    {
        return array_diff_key($this->exampleSuggestion(withMessages: true), array_flip(['requester_name', 'requester_email', 'messages_count', 'read_at']));
    }

    /** @return array<string, mixed> */
    private function errorResponses(): array
    {
        $error = fn (string $description, array $example, string $schema = 'Error') => [
            'description' => $description,
            'content' => ['application/json' => ['schema' => ['$ref' => "#/components/schemas/{$schema}"], 'example' => $example]],
        ];

        return [
            'Unauthenticated' => $error('No token, or the token is wrong, revoked or expired. Counts toward the failed-authentication block.', ['message' => 'Unauthenticated.']),
            'MissingAbility' => $error('The token lacks the ability this call needs, such as a read-only token writing.', ['message' => 'Invalid ability provided.']),
            'NotFound' => $error('Not found, or not yours.', ['message' => 'Not Found.']),
            'ValidationFailed' => $error('The input is not valid. `errors` lists the messages per field.', ['message' => 'The filament product id field is required.', 'errors' => ['filament_product_id' => ['The filament product id field is required.']]], 'ValidationError'),
            'TooManyRequests' => $error('Rate limit reached. Wait the number of seconds in the `Retry-After` header.', ['message' => 'Too Many Attempts.']),
        ];
    }

    /**
     * @param  array<string, mixed>  $success
     * @return array<int|string, mixed>
     */
    private function spoolResponses(array $success, bool $write = true): array
    {
        return array_filter([
            200 => $success,
            401 => ['$ref' => '#/components/responses/Unauthenticated'],
            403 => ['$ref' => '#/components/responses/MissingAbility'],
            404 => ['$ref' => '#/components/responses/NotFound'],
            422 => $write ? ['$ref' => '#/components/responses/ValidationFailed'] : null,
            429 => ['$ref' => '#/components/responses/TooManyRequests'],
        ]);
    }

    /** @return array<string, mixed> */
    private function ok(string $description, string $schema, array $example): array
    {
        return [
            'description' => $description,
            'content' => ['application/json' => ['schema' => ['$ref' => "#/components/schemas/{$schema}"], 'example' => $example]],
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $properties
     * @param  list<string>  $required
     * @return array<string, mixed>
     */
    private function jsonBody(array $properties, array $required = [], bool $optional = false): array
    {
        return [
            'required' => ! $optional,
            'content' => ['application/json' => ['schema' => array_filter([
                'type' => 'object',
                'required' => $required,
                'properties' => $properties,
            ])]],
        ];
    }

    /** @return array<string, mixed> */
    private function resolve(array $spec, array $item): array
    {
        if (! isset($item['$ref'])) {
            return $item;
        }

        return data_get($spec, str_replace('/', '.', substr($item['$ref'], 2)));
    }

    /**
     * @param  list<\BackedEnum>  $cases
     * @return list<string>
     */
    private function values(array $cases): array
    {
        return array_map(fn (\BackedEnum $case) => $case->value, $cases);
    }

    /** @return array<string, mixed> */
    private function exampleProduct(): array
    {
        return [
            'id' => 1,
            'brand' => 'Bambu Lab',
            'material' => 'PLA',
            'line' => 'PLA Basic',
            'article_name' => 'Jade White',
            'article_number' => '10100',
            'color_hex' => '#FFFFFF',
            'color_hex_2' => null,
            'color_family' => 'white',
            'diameter' => 1.75,
            'nominal_weight' => 1000,
            'has_refill' => true,
            'product_url' => null,
            'buy_url' => rtrim((string) config('services.bambulab.store_url'), '/').'/search?q=10100',
            'boxed_count' => 2,
            'on_spool_count' => 1,
            'owned_count' => 3,
            'updated_at' => '2026-11-06T10:00:00+00:00',
        ];
    }

    /** @return array{data: array<string, mixed>} */
    private function exampleSpool(): array
    {
        return ['data' => [
            'uuid' => '9d3c6f1e-4b7a-4c2e-9f1d-2a8b5e7c0d43',
            'product' => array_diff_key($this->exampleProduct(), array_flip(['boxed_count', 'on_spool_count', 'owned_count'])),
            'status' => SpoolStatus::OnSpool->value,
            'is_refill' => false,
            'purchased_at' => '2026-10-02',
            'created_at' => '2026-10-02T18:12:40+00:00',
            'updated_at' => '2026-11-01T09:30:00+00:00',
            'deleted_at' => null,
        ]];
    }

    /** @return array<string, mixed> */
    private function examplePrintRequest(bool $withChat = false): array
    {
        return [
            'uuid' => '6b1e0c3a-2f4d-4e8a-9c7b-1d5f3a9e2c80',
            'status' => PrintRequestStatus::Open->value,
            'requester_name' => 'Sam',
            'requester_email' => 'sam@example.com',
            'model_url' => null,
            'stl' => [
                'name' => 'benchy.stl',
                'size' => 1_210_884,
                'dimensions' => [60.0, 31.0, 48.0],
                'volume' => 15_420.5,
                'download_url' => url('/api/v1/print-requests/6b1e0c3a-2f4d-4e8a-9c7b-1d5f3a9e2c80/stl'),
            ],
            'estimate' => [
                'grams_low' => 6,
                'grams_high' => 10,
                'label' => '≈ 6–10 g of PLA',
                'price_label' => '≈ €0.11–0.18',
                'looks_mis_scaled' => false,
            ],
            'colors' => [['id' => 1, 'article_name' => 'Jade White', 'article_number' => '10100', 'material' => 'PLA', 'color_hex' => '#FFFFFF']],
            'notes' => 'Two please.',
            'reply' => 'Ready on Friday',
            'messages_count' => 1,
            ...($withChat ? [
                'messages' => [['from_owner' => true, 'body' => 'Ready on Friday', 'file' => null, 'created_at' => '2026-11-12T20:00:00+00:00']],
                'files' => [[
                    'id' => 7,
                    'name' => 'benchy.stl',
                    'size' => 1_210_884,
                    'download_url' => url('/api/v1/print-requests/6b1e0c3a-2f4d-4e8a-9c7b-1d5f3a9e2c80/files/7'),
                    'created_at' => '2026-11-12T19:04:11+00:00',
                ]],
            ] : []),
            'private_note' => null,
            'read_at' => null,
            'created_at' => '2026-11-12T19:04:11+00:00',
            'updated_at' => '2026-11-12T19:04:11+00:00',
        ];
    }

    /** @return array<string, mixed> */
    private function exampleSuggestion(bool $withMessages = false): array
    {
        return array_filter([
            'uuid' => 'c2a7e5d1-8b3f-4a6c-9e0d-7f1b2c3d4e5a',
            'status' => SuggestionStatus::Planned->value,
            'requester_name' => 'Sam',
            'requester_email' => 'sam@example.com',
            'body' => 'Could you stock a glow-in-the-dark PLA?',
            'messages_count' => 2,
            'messages' => $withMessages ? [
                ['from_owner' => true, 'body' => 'Good idea, ordering one.', 'created_at' => '2026-11-12T20:00:00+00:00'],
                ['from_owner' => false, 'body' => 'Thanks!', 'created_at' => '2026-11-12T20:15:00+00:00'],
            ] : null,
            'read_at' => '2026-11-12T19:30:00+00:00',
            'created_at' => '2026-11-12T19:10:00+00:00',
            'updated_at' => '2026-11-12T20:15:00+00:00',
        ], fn ($value) => $value !== null);
    }

    /** @return array<string, mixed> */
    private function exampleAccessRequest(): array
    {
        return [
            'id' => 3,
            'status' => AccessRequestStatus::Pending->value,
            'name' => 'Robin',
            'email' => 'robin@example.org',
            'message' => 'Sam told me about your printer.',
            'created_at' => '2026-11-13T08:45:00+00:00',
            'updated_at' => '2026-11-13T08:45:00+00:00',
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function examplePage(array $items, string $path, int $perPage = 50): array
    {
        $url = url('/api/v1'.$path);

        return [
            'data' => $items,
            'links' => ['first' => "{$url}?page=1", 'last' => "{$url}?page=1", 'prev' => null, 'next' => null],
            'meta' => ['current_page' => 1, 'from' => 1, 'last_page' => 1, 'path' => $url, 'per_page' => $perPage, 'to' => count($items), 'total' => count($items)],
        ];
    }

    /**
     * Limits shown on the docs page.
     *
     * @return array<string, string>
     */
    public function limits(): array
    {
        $limits = config('access.rate_limits');

        return [
            'Reads' => "{$limits['api_read_per_minute']} per minute per user",
            'Writes' => "{$limits['api_write_per_minute']} per minute and {$limits['api_write_per_day']} per day per user",
            'Any call' => "{$limits['api_ip_per_minute']} per minute per IP address",
            'Failed logins' => ThrottleAuthFailures::MAX_FAILURES.' wrong tokens or pairing codes block the IP for '.(ThrottleAuthFailures::DECAY_SECONDS / 60).' minutes',
            'Pairing' => '10 attempts per minute per IP address',
            'Tokens' => config('access.max_tokens_per_user').' active tokens per user',
        ];
    }
}
