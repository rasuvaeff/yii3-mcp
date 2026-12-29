<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Mcp\Tests\Doctor;

use Mcp\Server\Server;
use Mcp\Server\Session\FileSessionStore;
use Mcp\Server\Session\InMemorySessionStore;
use Mcp\Server\Session\SessionStoreInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Container\ContainerInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Rasuvaeff\Mcp\McpServerFactory;
use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Understudy;
use Rasuvaeff\Yii3Mcp\Doctor\CheckResult;
use Rasuvaeff\Yii3Mcp\Doctor\CheckStatus;
use Rasuvaeff\Yii3Mcp\Doctor\DoctorReport;
use Rasuvaeff\Yii3Mcp\Doctor\McpDoctor;
use Rasuvaeff\Yii3Mcp\Tests\Support\GreetingTool;
use Rasuvaeff\Yii3Mcp\Tests\Support\OpenApiFixture;
use Rasuvaeff\Yii3Mcp\Tests\Support\ReadOnlyDirectoryStreamWrapper;
use Rasuvaeff\Yii3Mcp\Tests\Support\RecordingRequestHandler;
use RuntimeException;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use Yiisoft\Test\Support\Container\SimpleContainer;

use function Rasuvaeff\Understudy\when;

#[Test]
#[Covers(McpDoctor::class)]
final class McpDoctorTest
{
    private string $sessionDir;

    #[BeforeTest]
    public function prepareSessionDir(): void
    {
        $this->sessionDir = sys_get_temp_dir() . '/yii3-mcp-doctor-' . bin2hex(random_bytes(8));
    }

    #[AfterTest]
    public function removeSessionDir(): void
    {
        if (is_dir($this->sessionDir)) {
            array_map(unlink(...), glob($this->sessionDir . '/*') ?: []);
            rmdir($this->sessionDir);
        }
    }

    public function healthyConfigurationPassesEveryCheck(): void
    {
        $report = $this->doctor()->diagnose();

        Assert::true($report->healthy());
        Assert::same($report->exitCode(), 0);
        Assert::true(in_array('service_http_message_serverrequestfactoryinterface', array_column($report->toArray()['checks'], 'name'), strict: true));
        // Disabled OpenAPI bridge is a skip, not a pass.
        Assert::same($this->check($report, 'openapi_spec')->status, CheckStatus::Skip);
    }

    public function disabledMcpAppsAreSkipped(): void
    {
        Assert::same($this->check($this->doctor()->diagnose(), 'mcp_apps')->status, CheckStatus::Skip);
    }

    public function enabledMcpAppsWithoutDefinitionsPass(): void
    {
        $check = $this->check($this->doctor(appsEnabled: true)->diagnose(), 'mcp_apps');

        Assert::same($check->status, CheckStatus::Pass);
        Assert::string($check->details)
            ->contains('io.modelcontextprotocol/ui')
            ->contains('no declarative apps');
    }

    public function declarativeAppsAreListed(): void
    {
        $check = $this->check(
            $this->doctor(appDefinitions: [
                ['uri' => 'ui://dashboard', 'name' => 'dashboard', 'html' => '<h1>Hi</h1>'],
            ])->diagnose(),
            'mcp_apps',
        );

        Assert::same($check->status, CheckStatus::Pass);
        Assert::string($check->details)->contains('1 declarative app(s): ui://dashboard');
    }

    public function malformedAppDefinitionFailsWithItsIndex(): void
    {
        $report = $this->doctor(appDefinitions: [
            ['uri' => 'ui://ok', 'name' => 'ok', 'html' => ''],
            ['uri' => 'app://wrong', 'name' => 'wrong', 'html' => ''],
        ])->diagnose();

        $check = $this->check($report, 'mcp_apps');

        Assert::false($report->healthy());
        Assert::same($check->status, CheckStatus::Fail);
        Assert::string($check->details)
            ->contains('App definition #1 is invalid')
            ->contains('app://wrong');
    }

    public function emptySecretFailsWithConfigExitCode(): void
    {
        $report = $this->doctor(secret: '')->diagnose();

        Assert::false($report->healthy());
        Assert::same($report->exitCode(), 2);
        Assert::same($this->check($report, 'endpoint_secret')->status, CheckStatus::Fail);
    }

    public function oauthWithoutASecretPasses(): void
    {
        $report = $this->doctor(secret: '', oauthConfigured: true)->diagnose();
        $check = $this->check($report, 'endpoint_secret');

        Assert::same($report->exitCode(), 0);
        Assert::same($check->status, CheckStatus::Pass);
        Assert::string($check->details)->contains('OAuth 2.1');
    }

    public function declaredExternalAuthSkipsTheSecretCheck(): void
    {
        $report = $this->doctor(secret: '', externalAuth: true)->diagnose();
        $check = $this->check($report, 'endpoint_secret');

        Assert::same($report->exitCode(), 0);
        Assert::same($check->status, CheckStatus::Skip);
        Assert::string($check->details)->contains('external_auth');
    }

    public function aConfiguredSecretIsStillReportedBesideOtherAuth(): void
    {
        $oauth = $this->check($this->doctor(oauthConfigured: true, externalAuth: true)->diagnose(), 'endpoint_secret');
        $clients = $this->check($this->doctor(secret: '', clientIds: ['ci'], oauthConfigured: true, externalAuth: true)->diagnose(), 'endpoint_secret');

        Assert::same($oauth->details, 'Configured (single secret)');
        Assert::string($clients->details)->contains('1 client(s)');
    }

    public function clientSecretsSatisfyTheSecretCheck(): void
    {
        $report = $this->doctor(secret: '', clientIds: ['ci', 'claude'])->diagnose();

        Assert::same($this->check($report, 'endpoint_secret')->status, CheckStatus::Pass);
        Assert::string($this->check($report, 'endpoint_secret')->details)->contains('2 client(s)');
        Assert::string($this->check($report, 'endpoint_secret')->details)->contains('claude');
    }

    public function bothSecretFormsTogetherFailTheSecretCheck(): void
    {
        $report = $this->doctor(secret: 'single', clientIds: ['ci'])->diagnose();

        Assert::same($this->check($report, 'endpoint_secret')->status, CheckStatus::Fail);
        Assert::same($report->exitCode(), 2);
        Assert::string($this->check($report, 'endpoint_secret')->details)->contains('exactly one');
    }

    public function uncreatableSessionDirectoryFailsWithStorageExitCode(): void
    {
        // A regular file at the path: mkdir cannot create a directory there.
        $file = sys_get_temp_dir() . '/yii3-mcp-doctor-file-' . bin2hex(random_bytes(8));
        touch($file);

        try {
            $report = $this->doctor(sessionDir: $file)->diagnose();
        } finally {
            unlink($file);
        }

        Assert::false($report->healthy());
        Assert::same($report->exitCode(), 3);
        Assert::string($this->check($report, 'session_directory')->details)->contains($file);
    }

    public function readOnlySessionDirectoryFailsTheWritabilityCheck(): void
    {
        stream_wrapper_register('mcp-readonly', ReadOnlyDirectoryStreamWrapper::class);

        try {
            $check = $this->check($this->doctor(sessionDir: 'mcp-readonly://sessions')->diagnose(), 'session_directory');
        } finally {
            stream_wrapper_unregister('mcp-readonly');
        }

        Assert::same($check->status, CheckStatus::Fail);
        Assert::same($check->details, 'Session directory "mcp-readonly://sessions" is not writable');
    }

    public function serviceThatThrowsOnResolutionIsReportedWithItsFeatureAndCause(): void
    {
        $container = new class implements ContainerInterface {
            #[\Override]
            public function has(string $id): bool
            {
                return true;
            }

            #[\Override]
            public function get(string $id): never
            {
                throw new RuntimeException('no ' . $id);
            }
        };

        $check = $this->check($this->doctor(container: $container)->diagnose(), 'service_http_message_responsefactoryinterface');

        Assert::same($check->status, CheckStatus::Fail);
        Assert::string($check->details)
            ->contains('Resolving ' . \Psr\Http\Message\ResponseFactoryInterface::class . ' for McpAction, McpListCommand/McpTester threw ')
            ->contains('no ' . \Psr\Http\Message\ResponseFactoryInterface::class);
    }

    public function aServiceRequiredTwiceForTheSameFeatureIsListedOnce(): void
    {
        $factory = new Psr17Factory();
        $doctor = new McpDoctor(
            container: new SimpleContainer([
                ClientInterface::class => $this->client(),
                RequestFactoryInterface::class => $factory,
                ServerRequestFactoryInterface::class => $factory,
                ResponseFactoryInterface::class => $factory,
                StreamFactoryInterface::class => $factory,
            ]),
            sessionStore: new InMemorySessionStore(),
            endpointSecret: 'test-secret',
            sessionDirectory: $this->sessionDir,
            openApiSpecPath: '',
            httpEntryPointEnabled: false,
            consoleEntryPointEnabled: false,
            openApiOperationsEnabled: true,
            openApiInProcess: true,
            openApiInProcessHandler: ServerRequestFactoryInterface::class,
        );

        $check = $this->check($doctor->diagnose(), 'service_http_message_serverrequestfactoryinterface');

        Assert::same($check->status, CheckStatus::Pass);
        Assert::same(
            $check->details,
            \Psr\Http\Message\ServerRequestFactoryInterface::class . ' is available for OpenAPI in-process execution',
        );
    }

    public function throwingSessionStoreFailsWithStorageExitCode(): void
    {
        $report = $this->doctor(store: $this->failingStore('disk on fire'))->diagnose();

        Assert::false($report->healthy());
        Assert::same($report->exitCode(), 3);
        Assert::string($this->check($report, 'session_store')->details)->contains('disk on fire');
    }

    public function missingSpecFileFailsWithConfigExitCode(): void
    {
        $report = $this->doctor(specPath: '/definitely/missing/openapi.json')->diagnose();

        Assert::false($report->healthy());
        Assert::same($report->exitCode(), 2);
        Assert::same($this->check($report, 'openapi_spec')->status, CheckStatus::Fail);
    }

    public function localFileSpecPathDoesNotRequireHttpClientServices(): void
    {
        // a LOCAL path (isUrl() === false) must not pull in ClientInterface/
        // RequestFactoryInterface — only a URL spec needs an HTTP client
        $path = sys_get_temp_dir() . '/yii3-mcp-doctor-spec-' . bin2hex(random_bytes(8)) . '.json';
        file_put_contents($path, json_encode(OpenApiFixture::spec(), JSON_THROW_ON_ERROR));

        try {
            $factory = new Psr17Factory();
            $doctor = new McpDoctor(
                container: new SimpleContainer([
                    ServerRequestFactoryInterface::class => $factory,
                    ResponseFactoryInterface::class => $factory,
                    StreamFactoryInterface::class => $factory,
                ]),
                sessionStore: new InMemorySessionStore(),
                endpointSecret: 'test-secret',
                sessionDirectory: $this->sessionDir,
                openApiSpecPath: $path,
            );

            $checks = array_column($doctor->diagnose()->toArray()['checks'], 'name');

            Assert::false(in_array('service_psr_http_client_clientinterface', $checks, strict: true));
            Assert::false(in_array('service_http_message_requestfactoryinterface', $checks, strict: true));
        } finally {
            unlink($path);
        }
    }

    public function inProcessExecutionRequiresServerRequestFactoryAndTheHandler(): void
    {
        $path = sys_get_temp_dir() . '/yii3-mcp-doctor-spec-' . bin2hex(random_bytes(8)) . '.json';
        file_put_contents($path, json_encode(OpenApiFixture::spec(), JSON_THROW_ON_ERROR));

        try {
            $factory = new Psr17Factory();
            $doctor = new McpDoctor(
                container: new SimpleContainer([
                    ServerRequestFactoryInterface::class => $factory,
                    StreamFactoryInterface::class => $factory,
                    RecordingRequestHandler::class => new RecordingRequestHandler(),
                ]),
                sessionStore: new InMemorySessionStore(),
                endpointSecret: 'test-secret',
                sessionDirectory: $this->sessionDir,
                openApiSpecPath: $path,
                openApiOperationsEnabled: true,
                openApiInProcess: true,
                openApiInProcessHandler: RecordingRequestHandler::class,
            );

            $names = array_column($doctor->diagnose()->toArray()['checks'], 'name');

            // psr15 mode swaps the transport services: server-request factory
            // and the configured handler are required…
            Assert::true(in_array('service_http_message_serverrequestfactoryinterface', $names, strict: true));
            Assert::true(in_array('service_rasuvaeff_yii3mcp_tests_support_recordingrequesthandler', $names, strict: true));

            // …and the outbound transport is not
            Assert::false(in_array('service_psr_http_client_clientinterface', $names, strict: true));
        } finally {
            unlink($path);
        }
    }

    public function urlSpecIsSkippedWithoutProbeAndTheReportStaysHealthy(): void
    {
        $report = $this->doctor(specPath: 'https://api.example.test/openapi.json')->diagnose();

        Assert::true($report->healthy());
        // Both the spec fetch and the server build (which loads the spec
        // eagerly) stay off the network without --probe.
        Assert::same($this->check($report, 'openapi_spec')->status, CheckStatus::Skip);
        Assert::same($this->check($report, 'server_build')->status, CheckStatus::Skip);
    }

    public function probeFetchesTheUrlSpecAndPasses(): void
    {
        $client = $this->client(body: json_encode(OpenApiFixture::spec(), JSON_THROW_ON_ERROR));

        $report = $this->doctor(specPath: 'https://api.example.test/openapi.json', httpClient: $client)->diagnose(probeUpstream: true);

        Assert::same($this->check($report, 'openapi_spec')->status, CheckStatus::Pass);
    }

    public function probeFailureIsReportedWithUpstreamExitCode(): void
    {
        $client = $this->client(statusCode: 500, body: 'boom');

        $report = $this->doctor(specPath: 'https://api.example.test/openapi.json', httpClient: $client)->diagnose(probeUpstream: true);

        Assert::false($report->healthy());
        Assert::same($report->exitCode(), 4);
    }

    public function unresolvableServerFailsTheBuildCheck(): void
    {
        $report = $this->doctor(withServer: false)->diagnose();

        Assert::false($report->healthy());
        Assert::same($this->check($report, 'server_build')->status, CheckStatus::Fail);
        Assert::same($report->exitCode(), 2);
    }

    public function createsAMissingSessionDirectoryOwnerOnly(): void
    {
        // even with the most permissive umask the created directory must be
        // owner-only — session JSON is confidential
        $previousUmask = umask(0);

        try {
            $report = $this->doctor()->diagnose();
        } finally {
            umask($previousUmask);
        }

        Assert::same($this->check($report, 'session_directory')->status, CheckStatus::Pass);
        Assert::same(substr(sprintf('%o', (int) fileperms($this->sessionDir)), -3), '700');
    }

    public function parentsCreatedForAMissingSessionDirectoryAreOwnerOnlyToo(): void
    {
        $previousUmask = umask(0);

        try {
            $report = $this->doctor(sessionDir: $this->sessionDir . '/outer/inner')->diagnose();
        } finally {
            umask($previousUmask);
        }

        try {
            Assert::same($this->check($report, 'session_directory')->status, CheckStatus::Pass);
            // the explicit chmod only reaches the leaf: the parents carry the
            // mode mkdir() was asked for
            Assert::same(substr(sprintf('%o', (int) fileperms($this->sessionDir . '/outer')), -3), '700');
        } finally {
            @rmdir($this->sessionDir . '/outer/inner');
            @rmdir($this->sessionDir . '/outer');
        }
    }

    public function groupReadableSessionDirectoryFailsTheConfidentialityCheck(): void
    {
        mkdir($this->sessionDir, 0o750, recursive: true);
        chmod($this->sessionDir, 0o750);

        $report = $this->doctor()->diagnose();

        $check = $this->check($report, 'session_directory');
        Assert::same($check->status, CheckStatus::Fail);
        Assert::string($check->details)
            ->contains('accessible to other OS users')
            ->contains('mode 750');
    }

    public function othersExecuteBitAloneFailsTheConfidentialityCheck(): void
    {
        // 0o701: the LOWEST access bit others can hold — the check must
        // cover the full group+others mask, not just the readable bits
        mkdir($this->sessionDir, 0o701, recursive: true);
        chmod($this->sessionDir, 0o701);

        $report = $this->doctor()->diagnose();

        $check = $this->check($report, 'session_directory');
        Assert::same($check->status, CheckStatus::Fail);
        Assert::string($check->details)->contains('mode 701');
    }

    public function credentialBearingSpecUrlIsRedactedInTheReport(): void
    {
        $report = $this->doctor(specPath: 'https://svc:hunter2@spec.example.test/openapi.json')
            ->diagnose(probeUpstream: true);

        $check = $this->check($report, 'openapi_spec');
        Assert::same($check->status, CheckStatus::Fail);
        Assert::string($check->details)->contains('https://***@spec.example.test/openapi.json');
        Assert::false(str_contains($check->details, 'hunter2'));
    }

    public function exceptionDetailsAreRedactedAndTruncated(): void
    {
        $store = $this->failingStore('token leak https://svc:hunter2@internal.test/x ' . str_repeat('A', 600));

        $report = $this->doctor(store: $store)->diagnose();

        $details = $this->check($report, 'session_store')->details;
        Assert::string($details)
            ->contains('https://***@internal.test/x')
            ->contains('…');
        Assert::false(str_contains($details, 'hunter2'));
        // the ellipsis marks what was CUT OFF — it must trail the kept
        // content, not lead it
        Assert::true(str_ends_with($details, '…'));
        Assert::string($details)->contains('RuntimeException: token leak');
    }

    public function exceptionMessageAtTheTruncationBoundaryIsKeptWhole(): void
    {
        $report = $this->doctor(store: $this->failingStore(str_repeat('B', 500)))->diagnose();

        $details = $this->check($report, 'session_store')->details;
        Assert::string($details)->contains(str_repeat('B', 500));
        Assert::false(str_contains($details, '…'));
    }

    public function exceptionMessageOverTheBoundaryKeepsExactlyFiveHundredBytes(): void
    {
        $report = $this->doctor(store: $this->failingStore(str_repeat('C', 700)))->diagnose();

        $details = $this->check($report, 'session_store')->details;

        // exactly 500 kept bytes, then the ellipsis marker — neither 499 nor 501
        Assert::same($details, 'Session round-trip threw RuntimeException: ' . str_repeat('C', 500) . '…');
    }

    public function nonUtf8ExceptionMessageBecomesAPlaceholder(): void
    {
        $report = $this->doctor(store: $this->failingStore("\xFF\xFE"))->diagnose();

        Assert::string($this->check($report, 'session_store')->details)
            ->contains('<non-UTF-8 exception message, 2 bytes>');
    }

    public function sessionProbeLeavesNoSessionBehind(): void
    {
        $store = new FileSessionStore(directory: $this->sessionDir, ttl: 3600);

        $report = $this->doctor(store: $store)->diagnose();

        Assert::same($this->check($report, 'session_store')->status, CheckStatus::Pass);
        Assert::same(glob($this->sessionDir . '/*'), []);
    }

    public function storeThatDoesNotReadBackTheProbeFails(): void
    {
        $store = Understudy::for(SessionStoreInterface::class);
        // accepts the probe write but never reads anything back — a store
        // whose disk silently drops data
        when(fn() => $store->write(Arg::any(), Arg::any()))->returns(true);
        when(fn() => $store->read(Arg::any()))->returns(false);

        $report = $this->doctor(store: $store)->diagnose();

        Assert::false($report->healthy());
        Assert::same($this->check($report, 'session_store')->status, CheckStatus::Fail);
        Assert::string($this->check($report, 'session_store')->details)->contains('did not read back');
    }

    public function probeWithAMisboundRequestFactoryReportsTheBindingProblem(): void
    {
        $doctor = new McpDoctor(
            container: new SimpleContainer([
                ClientInterface::class => $this->client(),
                RequestFactoryInterface::class => new \stdClass(),
            ]),
            sessionStore: new InMemorySessionStore(),
            endpointSecret: 'test-secret',
            sessionDirectory: $this->sessionDir,
            openApiSpecPath: 'https://api.example.test/openapi.json',
        );

        $report = $doctor->diagnose(probeUpstream: true);

        Assert::same($this->check($report, 'openapi_spec')->status, CheckStatus::Fail);
        Assert::string($this->check($report, 'openapi_spec')->details)->contains('must be bound in the container');

        // a bound-but-wrong-type service must fail its OWN check too, not
        // silently report Pass because the type mismatch was ignored
        $serviceCheck = $this->check($report, 'service_http_message_requestfactoryinterface');
        Assert::same($serviceCheck->status, CheckStatus::Fail);
        Assert::string($serviceCheck->details)->contains('resolves to stdClass');
    }

    public function reportNeverContainsTheSecret(): void
    {
        $report = $this->doctor(secret: 'super-secret-value')->diagnose();

        $json = json_encode($report->toArray(), JSON_THROW_ON_ERROR);

        Assert::false(str_contains($json, 'super-secret-value'));
    }

    public function reportNeverContainsConfiguredHeaderValues(): void
    {
        $client = $this->client(statusCode: 500, body: 'boom');

        $report = $this->doctor(
            specPath: 'https://api.example.test/openapi.json',
            httpClient: $client,
            headers: ['Authorization' => 'Bearer token-value'],
        )->diagnose(probeUpstream: true);

        $json = json_encode($report->toArray(), JSON_THROW_ON_ERROR);

        Assert::false(str_contains($json, 'token-value'));
    }

    public function reportsTheExactMissingConsoleFactory(): void
    {
        $factory = new Psr17Factory();
        $server = (new McpServerFactory(
            container: new SimpleContainer([GreetingTool::class => new GreetingTool(prefix: 'Hello')]),
            sessionStore: new InMemorySessionStore(),
        ))->create([GreetingTool::class]);
        $doctor = new McpDoctor(
            container: new SimpleContainer([
                Server::class => $server,
                ResponseFactoryInterface::class => $factory,
                StreamFactoryInterface::class => $factory,
            ]),
            sessionStore: new InMemorySessionStore(),
            endpointSecret: 'test-secret',
            sessionDirectory: $this->sessionDir,
            openApiSpecPath: '',
        );

        $check = $this->check($doctor->diagnose(), 'service_http_message_serverrequestfactoryinterface');

        Assert::same($check->status, CheckStatus::Fail);
        Assert::string($check->details)->contains(ServerRequestFactoryInterface::class);
        Assert::false(str_contains($check->details, RequestFactoryInterface::class . ';'));
        // an unbound service must fail with "Missing ...", not fall through
        // to the container's own NotFoundException wording
        Assert::true(str_starts_with($check->details, 'Missing '));
    }

    public function toolResultCacheEnabledWithoutABoundCacheFails(): void
    {
        $factory = new Psr17Factory();
        $doctor = new McpDoctor(
            container: new SimpleContainer([
                ClientInterface::class => $this->client(),
                RequestFactoryInterface::class => $factory,
                ServerRequestFactoryInterface::class => $factory,
                ResponseFactoryInterface::class => $factory,
                StreamFactoryInterface::class => $factory,
            ]),
            sessionStore: new InMemorySessionStore(),
            endpointSecret: 'test-secret',
            sessionDirectory: $this->sessionDir,
            openApiSpecPath: '',
            toolResultCacheEnabled: true,
        );

        $check = $this->check($doctor->diagnose(), 'service_simplecache_cacheinterface');

        Assert::same($check->status, CheckStatus::Fail);
        Assert::string($check->details)->contains('Tool result cache');
    }

    public function toolResultCacheDisabledSkipsTheCheck(): void
    {
        $report = $this->doctor()->diagnose();

        Assert::true($report->healthy());
    }

    public function expectedProductionHostMustBeAllowListed(): void
    {
        $report = $this->doctor(expectedHttpHost: 'mcp.example.test')->diagnose();

        Assert::same($this->check($report, 'allowed_host')->status, CheckStatus::Fail);
        Assert::string($this->check($report, 'allowed_host')->details)->contains('mcp.example.test');
    }

    public function expectedProductionHostPassesWhenAllowListed(): void
    {
        $report = $this->doctor(
            expectedHttpHost: 'mcp.example.test',
            allowedHosts: ['mcp.example.test'],
        )->diagnose();

        Assert::same($this->check($report, 'allowed_host')->status, CheckStatus::Pass);
    }

    public function expectedHostMatchingIsCaseInsensitive(): void
    {
        $report = $this->doctor(
            expectedHttpHost: 'MCP.EXAMPLE.TEST',
            allowedHosts: ['unused.example.test', 'mcp.example.test'],
        )->diagnose();

        Assert::same($this->check($report, 'allowed_host')->status, CheckStatus::Pass);
    }

    public function allowedHostMatchingIsCaseInsensitiveAcrossTheFullList(): void
    {
        $report = $this->doctor(
            expectedHttpHost: 'mcp.example.test',
            allowedHosts: ['unused.example.test', 'MCP.EXAMPLE.TEST'],
        )->diagnose();

        Assert::same($this->check($report, 'allowed_host')->status, CheckStatus::Pass);
    }

    public function loopbackHostsAreAlwaysAllowed(): void
    {
        $report = $this->doctor(expectedHttpHost: '127.0.0.1')->diagnose();

        Assert::same($this->check($report, 'allowed_host')->status, CheckStatus::Pass);
    }

    public function expectedHostWithAPortMatchesTheAllowListedHostname(): void
    {
        // the SDK's own runtime check (DnsRebindingProtectionMiddleware)
        // strips the port from the real Host header before comparing against
        // a port-less allowedHosts entry — the Doctor check must do the same,
        // or it false-negatives on a host the runtime actually allows
        $report = $this->doctor(
            expectedHttpHost: 'mcp.example.test:8080',
            allowedHosts: ['mcp.example.test'],
        )->diagnose();

        Assert::same($this->check($report, 'allowed_host')->status, CheckStatus::Pass);
    }

    public function expectedIpv6HostStaysBracketedAndIsNotPortStripped(): void
    {
        $report = $this->doctor(expectedHttpHost: '[::1]')->diagnose();

        Assert::same($this->check($report, 'allowed_host')->status, CheckStatus::Pass);
    }

    /**
     * A PSR-18 double answering every request with the same canned response.
     */
    private function client(int $statusCode = 200, string $body = '{"ok":true}'): ClientInterface
    {
        $client = Understudy::for(ClientInterface::class);
        when(fn() => $client->sendRequest(Arg::any()))
            ->returns(new Response($statusCode, ['Content-Type' => 'application/json'], $body));

        return $client;
    }

    /**
     * A session store double whose probe round-trip fails on the write
     * itself, carrying $message into the report.
     */
    private function failingStore(string $message): SessionStoreInterface
    {
        $store = Understudy::for(SessionStoreInterface::class);
        when(fn() => $store->write(Arg::any(), Arg::any()))->throws(new RuntimeException($message));

        return $store;
    }

    /**
     * @param array<string, string> $headers
     * @param list<string> $clientIds
     */
    public function handshakeOnlyServerSaysModernClientsAreTurnedAway(): void
    {
        $check = $this->check($this->doctor(modernEra: false)->diagnose(), 'protocol_eras');

        Assert::same($check->status, CheckStatus::Pass);
        Assert::string($check->details)->contains('does not fall back to initialize');
    }

    /**
     * A single endpoint_secret is one client ("default"): on the stateless era
     * every caller then draws from ONE budget — worth saying before production
     * finds out.
     */
    public function singleSecretBudgetIsSharedOnTheStatelessEra(): void
    {
        $check = $this->check($this->doctor(toolCallBudget: true)->diagnose(), 'protocol_eras');

        Assert::string($check->details)->contains('every caller is client "default" and shares ONE budget');
    }

    public function perClientSecretsBudgetIsPerClient(): void
    {
        $check = $this->check($this->doctor(secret: '', clientIds: ['a', 'b'], toolCallBudget: true)->diagnose(), 'protocol_eras');

        Assert::string($check->details)->contains('per client id and window');
    }

    public function missingBusAndKeyAreReported(): void
    {
        $details = $this->check($this->doctor()->diagnose(), 'protocol_eras')->details;

        Assert::string($details)->contains('no notifications.bus');
        Assert::string($details)->contains('no request_state.key');
    }

    public function aKeyOfExactlyTheMinimumLengthPasses(): void
    {
        $check = $this->check($this->doctor(requestStateKeyBytes: 32)->diagnose(), 'protocol_eras');

        Assert::same($check->status, CheckStatus::Pass);
        Assert::true(str_starts_with($check->details, 'Handshake and stateless 2026-07-28 eras; '));
    }

    public function tooShortRequestStateKeyFails(): void
    {
        $check = $this->check($this->doctor(requestStateKeyBytes: 16)->diagnose(), 'protocol_eras');

        Assert::same($check->status, CheckStatus::Fail);
        Assert::string($check->details)->contains('16 bytes; the SDK requires at least 32');
    }

    /**
     * The stateless budget and the PSR-16 bus both live in the container's
     * cache: a missing one is a build failure the doctor names first.
     */
    public function statelessBudgetAndPsr16BusRequireACache(): void
    {
        $check = $this->check($this->doctor(toolCallBudget: true, notificationBus: 'psr16')->diagnose(), 'service_simplecache_cacheinterface');

        Assert::same($check->status, CheckStatus::Fail);
        Assert::string($check->details)->contains('Stateless tool-call budget, Notification bus');
    }

    public function aPsr6BusRequiresACachePool(): void
    {
        $check = $this->check($this->doctor(notificationBus: 'psr6')->diagnose(), 'service_cache_cacheitempoolinterface');

        Assert::same($check->status, CheckStatus::Fail);
        Assert::string($check->details)->contains('Notification bus');
    }

    private function doctor(
        string $secret = 'test-secret',
        ?string $sessionDir = null,
        ?SessionStoreInterface $store = null,
        string $specPath = '',
        ?ClientInterface $httpClient = null,
        bool $withServer = true,
        ?ContainerInterface $container = null,
        array $headers = [],
        array $clientIds = [],
        string $expectedHttpHost = '',
        array $allowedHosts = [],
        bool $appsEnabled = false,
        array $appDefinitions = [],
        bool $modernEra = true,
        bool $toolCallBudget = false,
        string $notificationBus = '',
        int $requestStateKeyBytes = 0,
        bool $oauthConfigured = false,
        bool $externalAuth = false,
    ): McpDoctor {
        $factory = new Psr17Factory();
        $definitions = [
            ClientInterface::class => $httpClient ?? $this->client(),
            RequestFactoryInterface::class => $factory,
            ServerRequestFactoryInterface::class => $factory,
            ResponseFactoryInterface::class => $factory,
            StreamFactoryInterface::class => $factory,
        ];

        if ($withServer) {
            $definitions[Server::class] = (new McpServerFactory(
                container: new SimpleContainer([GreetingTool::class => new GreetingTool(prefix: 'Hello')]),
                sessionStore: new InMemorySessionStore(),
            ))->create([GreetingTool::class]);
        }

        return new McpDoctor(
            container: $container ?? new SimpleContainer($definitions),
            sessionStore: $store ?? new InMemorySessionStore(),
            endpointSecret: $secret,
            sessionDirectory: $sessionDir ?? $this->sessionDir,
            openApiSpecPath: $specPath,
            openApiHeaders: $headers,
            clientSecretIds: $clientIds,
            expectedHttpHost: $expectedHttpHost,
            allowedHosts: $allowedHosts,
            appsEnabled: $appsEnabled,
            appDefinitions: $appDefinitions,
            modernEra: $modernEra,
            toolCallBudgetEnabled: $toolCallBudget,
            notificationBus: $notificationBus,
            requestStateKeyBytes: $requestStateKeyBytes,
            oauthConfigured: $oauthConfigured,
            externalAuth: $externalAuth,
        );
    }

    private function check(DoctorReport $report, string $name): CheckResult
    {
        foreach ($report->checks as $check) {
            if ($check->name === $name) {
                return $check;
            }
        }

        throw new \LogicException(sprintf('Doctor check "%s" was not found', $name));
    }
}
