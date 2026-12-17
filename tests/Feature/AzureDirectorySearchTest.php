<?php

use App\Models\User;
use App\Services\MicrosoftGraphService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Testing\TestResponse;
use Microsoft\Graph\GraphRequestAdapter;
use Microsoft\Graph\GraphServiceClient;
use Microsoft\Kiota\Abstractions\Authentication\AnonymousAuthenticationProvider;
use Microsoft\Kiota\Authentication\Oauth\ClientCredentialContext;
use Psr\Http\Message\RequestInterface;

/**
 * Bind a Graph service whose HTTP calls answer with $users and are recorded in $history
 *
 * @param  list<array<string, mixed>>  $users
 * @param  array<int, array{request: RequestInterface}>  $history
 * @param  list<string>  $emailDomains
 */
function fakeGraphDirectory(array $users, array &$history, array $emailDomains = ['dfo-mpo.gc.ca']): void
{
    $handler = HandlerStack::create(new MockHandler([
        new Response(200, ['Content-Type' => 'application/json'], json_encode(['value' => $users])),
    ]));
    $handler->push(Middleware::history($history));

    $adapter = new GraphRequestAdapter(new AnonymousAuthenticationProvider, new Client(['handler' => $handler]));

    app()->instance(MicrosoftGraphService::class, new MicrosoftGraphService(
        new GraphServiceClient(new ClientCredentialContext('tenant', 'client', 'secret'), requestAdapter: $adapter),
        $emailDomains,
    ));
}

/**
 * The query parameters Graph received
 *
 * @param  array<int, array{request: RequestInterface}>  $history
 * @return array<string, string>
 */
function graphQuery(array $history): array
{
    parse_str($history[0]['request']->getUri()->getQuery(), $query);

    return $query;
}

function searchDirectory(string $search): TestResponse
{
    return test()->actingAs(User::factory()->create())
        ->postJson('api/azure-directory/users', ['search' => $search]);
}

test('it searches the directory by name or email within the configured domain', function (): void {
    $history = [];
    fakeGraphDirectory([[
        'id' => 'abc-123',
        'displayName' => 'Josiah Carberry',
        'givenName' => 'Josiah',
        'surname' => 'Carberry',
        'jobTitle' => 'Research Scientist',
        'mail' => 'josiah.carberry@dfo-mpo.gc.ca',
        'preferredLanguage' => 'fr-CA',
    ]], $history);

    searchDirectory('Carberry')
        ->assertOk()
        ->assertJsonPath('data.0.data', [
            'id' => 'abc-123',
            'display_name' => 'Josiah Carberry',
            'first_name' => 'Josiah',
            'last_name' => 'Carberry',
            'job_title' => 'Research Scientist',
            'email' => 'josiah.carberry@dfo-mpo.gc.ca',
            'locale' => 'fr',
        ]);

    expect(graphQuery($history))
        ->toMatchArray([
            '$search' => '"displayName:carberry" OR "mail:carberry"',
            '$filter' => "endswith(mail, '@dfo-mpo.gc.ca')",
        ])
        ->and($history[0]['request']->getHeaderLine('ConsistencyLevel'))->toBe('eventual');
});

test('quotes in the search term cannot change the query', function (string $search, string $expectedSearch): void {
    $history = [];
    fakeGraphDirectory([], $history);

    searchDirectory($search)->assertOk()->assertJsonCount(0, 'data');

    expect(graphQuery($history))->toMatchArray([
        '$search' => $expectedSearch,
        '$filter' => "endswith(mail, '@dfo-mpo.gc.ca')",
    ]);
})->with([
    'single quote' => ["o'brien", '"displayName:o\'brien" OR "mail:o\'brien"'],
    'odata filter breakout' => ["x') or startswith(mail,'", '"displayName:x\') or startswith(mail,\'" OR "mail:x\') or startswith(mail,\'"'],
    'double quote' => ['abc" OR "mail:', '"displayName:abc\" or \"mail:" OR "mail:abc\" or \"mail:"'],
    'backslash' => ['abc\\', '"displayName:abc\\\\" OR "mail:abc\\\\"'],
]);

test('it searches within any of the allowed registration domains', function (): void {
    $history = [];
    fakeGraphDirectory([], $history, emailDomains: ['dfo-mpo.gc.ca', 'example.com']);

    searchDirectory('carberry')->assertOk();

    expect(graphQuery($history)['$filter'])
        ->toBe("(endswith(mail, '@dfo-mpo.gc.ca') or endswith(mail, '@example.com'))");
});

test('it searches the whole directory when no email domain is configured', function (array $emailDomains): void {
    $history = [];
    fakeGraphDirectory([], $history, emailDomains: $emailDomains);

    searchDirectory('carberry')->assertOk();

    expect(graphQuery($history))->not->toHaveKey('$filter');
})->with([
    'no domains' => [[]],
    'empty env value' => [['']],
]);
