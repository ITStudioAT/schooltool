---
paths:
  - '{app/Services/CloudwaysApiClient.php,app/Console/Commands/CloudwaysPullCommand.php,tests/Feature/Console/CloudwaysPullCommandTest.php,scripts/pdeploy_cloudways.sh}'
---

# Console

## Enforce main in effective Cloudways pull configuration
Cloudways API deployment must accept exactly services.cloudways.deployment.branch === 'main' before either history/preflight or POST /git/pull. Check Laravel config(), not env(), because production config may be cached. Reject an invalid branch before pdeploy enters maintenance; retain regressions for direct client calls and a cached feature branch despite a main process environment.

## Restrict authenticated Cloudways requests to the documented API
Validate the effective base URL against `https://api.cloudways.com/api/v2` before attaching an access token. Disable redirects and handle any 3xx as an error without exposing the response body or redirect target. Use Laravel HTTP fakes for the approved URL in tests.
