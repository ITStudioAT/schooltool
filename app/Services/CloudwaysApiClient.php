<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

class CloudwaysApiClient
{
    private const API_BASE_URL = 'https://api.cloudways.com/api/v2';

    /** @return array<int, string> */
    public function missingConfiguration(): array
    {
        $missingConfiguration = [];

        if ($this->configuredString('access_token') === null) {
            $missingConfiguration[] = 'CLOUDWAYS_API_ACCESS_TOKEN';
        }

        if ($this->configuredId('server_id') === null) {
            $missingConfiguration[] = 'CLOUDWAYS_SERVER_ID';
        }

        if ($this->configuredId('app_id') === null) {
            $missingConfiguration[] = 'CLOUDWAYS_APP_ID';
        }

        if ($this->configuredString('branch') === null) {
            $missingConfiguration[] = 'CLOUDWAYS_DEPLOY_BRANCH';
        }

        return $missingConfiguration;
    }

    public function startGitPull(): void
    {
        $this->assertMainBranch();

        $serverId = $this->configuredId('server_id');
        $appId = $this->configuredId('app_id');
        $branch = $this->configuredString('branch');

        if ($this->missingConfiguration() !== [] || $serverId === null || $appId === null || $branch === null) {
            throw new RuntimeException('Cloudways deployment API configuration is incomplete.');
        }

        $payload = [
            'server_id' => $serverId,
            'app_id' => $appId,
            'branch_name' => $branch,
        ];
        $deployPath = $this->configuredString('deploy_path');

        if ($deployPath !== null) {
            $payload['deploy_path'] = $deployPath;
        }

        try {
            $response = $this->request()->asForm()->post('/git/pull', $payload);
            $this->throwForFailure($response);
        } catch (ConnectionException $exception) {
            throw new RuntimeException('Could not connect to the Cloudways deployment API.', previous: $exception);
        } catch (RequestException $exception) {
            throw $this->sanitizedRequestException($exception);
        }
    }

    /** @return array<int, array<string, mixed>> */
    public function gitDeploymentHistory(): array
    {
        $this->assertMainBranch();

        $serverId = $this->configuredId('server_id');
        $appId = $this->configuredId('app_id');

        if ($serverId === null || $appId === null) {
            throw new RuntimeException('Cloudways deployment API configuration is incomplete.');
        }

        try {
            $response = $this->request()
                ->retry(
                    [250, 750],
                    when: fn (?Throwable $exception): bool => $exception instanceof ConnectionException
                        || ($exception instanceof RequestException && $exception->response->serverError()),
                )
                ->get('/git/history', [
                    'server_id' => $serverId,
                    'app_id' => $appId,
                ]);
            $this->throwForFailure($response);
        } catch (ConnectionException $exception) {
            throw new RuntimeException('Could not connect to the Cloudways deployment API.', previous: $exception);
        } catch (RequestException $exception) {
            throw $this->sanitizedRequestException($exception);
        }

        $deployments = $response->json('logs');

        if (! is_array($deployments)) {
            throw new UnexpectedValueException('Cloudways returned an invalid Git deployment history.');
        }

        foreach ($deployments as $deployment) {
            if (! is_array($deployment)) {
                throw new UnexpectedValueException('Cloudways returned an invalid Git deployment history entry.');
            }
        }

        return array_values($deployments);
    }

    private function assertMainBranch(): void
    {
        if (config('services.cloudways.deployment.branch') !== 'main') {
            throw new RuntimeException('Cloudways deployment requires the configured main branch. Check CLOUDWAYS_DEPLOY_BRANCH and cached configuration before retrying.');
        }
    }

    private function request(): PendingRequest
    {
        $accessToken = $this->configuredString('access_token');

        if ($accessToken === null) {
            throw new RuntimeException('Cloudways API access token is not configured.');
        }

        $baseUrl = config('services.cloudways.deployment.base_url', self::API_BASE_URL);
        if (! is_string($baseUrl) || rtrim($baseUrl, '/') !== self::API_BASE_URL) {
            throw new RuntimeException('CLOUDWAYS_API_BASE_URL must use https://api.cloudways.com/api/v2.');
        }

        return Http::baseUrl(self::API_BASE_URL)
            ->acceptJson()
            ->withToken($accessToken)
            ->withoutRedirecting()
            ->connectTimeout(max(1, (int) config('services.cloudways.deployment.connect_timeout', 5)))
            ->timeout(max(1, (int) config('services.cloudways.deployment.timeout', 20)));
    }

    private function throwForFailure(Response $response): void
    {
        if ($response->successful()) {
            return;
        }

        if ($response->redirect()) {
            throw new RuntimeException("Cloudways API returned a redirect with HTTP status {$response->status()}.");
        }

        try {
            $response->throw();
        } catch (RequestException $exception) {
            throw $this->sanitizedRequestException($exception);
        }
    }

    private function sanitizedRequestException(RequestException $exception): RuntimeException
    {
        return new RuntimeException(
            "Cloudways API request failed with HTTP status {$exception->response->status()}.",
            previous: $exception,
        );
    }

    private function configuredId(string $key): ?int
    {
        $value = config("services.cloudways.deployment.{$key}");

        if (! is_numeric($value) || (int) $value <= 0) {
            return null;
        }

        return (int) $value;
    }

    private function configuredString(string $key): ?string
    {
        $value = config("services.cloudways.deployment.{$key}");

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }
}
