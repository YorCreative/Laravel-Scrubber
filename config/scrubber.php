<?php

return [
    /**
     * Specify the string to use to redact the data
     */
    'redaction' => '**redacted**',

    'secret_manager' => [
        /**
         * Encrypts loaded secrets in memory. Must fit the cipher. Either the
         * raw key, or base64 with a "base64:" prefix, as Laravel writes
         * APP_KEY.
         */
        'key' => env('APP_KEY'),
        'cipher' => 'AES-256-CBC',
        'enabled' => false,
        /**
         * When true, a provider, key, listed secret or Vault directory that
         * fails to load is skipped, everything else still loads, and a
         * warning is logged. When false, the first failure (including an
         * enabled provider that is not registered) throws a
         * SecretProviderException from wherever the scrubber is first used,
         * which may be inside a log call.
         */
        'continue_on_failure' => true,
        /**
         * With continue_on_failure false: for this many seconds after a failed
         * load, keep throwing without calling the providers again. The timer
         * spans requests and jobs in long-lived workers (queue:work, Horizon,
         * Octane). PHP-FPM resets it between requests, even when reusing a
         * worker process. 0 retries on every use.
         */
        'retry_after' => 30,
        /**
         * Minimum length, in UTF-8 characters, for a secret value to be
         * scrubbed. The default of 0 keeps short values eligible for
         * redaction, including with an older published config. Set a positive
         * value to skip shorter secrets, such as the 1 in {"pool": 1}, which
         * would otherwise redact every 1 logged. This setting is independent of
         * config_loader_min_length. Empty and blank values never load.
         */
        'min_length' => 0,
        'providers' => [
            'gitlab' => [
                /**
                 * Enable the GitLab secret manager
                 */
                'enabled' => false,
                'project_id' => env('GITLAB_PROJECT_ID'),
                'token' => env('GITLAB_TOKEN'),
                'host' => 'https://gitlab.com',
                /**
                 * `*` will grab all the secrets, if you want specific variables
                 * define the keys in an array
                 */
                'keys' => ['*'],
            ],
            'aws' => [
                /**
                 * Enable the AWS Secrets Manager provider
                 * Requires: composer require aws/aws-sdk-php
                 */
                'enabled' => false,
                'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
                'version' => 'latest',
                /**
                 * AWS credentials (optional - falls back to default credential chain)
                 * The SDK will automatically use:
                 * - Environment variables (AWS_ACCESS_KEY_ID, AWS_SECRET_ACCESS_KEY)
                 * - IAM instance profile (EC2)
                 * - ECS task role
                 * - Web identity token (EKS)
                 */
                'credentials' => [
                    'key' => env('AWS_ACCESS_KEY_ID'),
                    'secret' => env('AWS_SECRET_ACCESS_KEY'),
                ],
                /**
                 * `*` will grab all secrets, or specify an array of secret names/ARNs
                 */
                'keys' => ['*'],
            ],
            'vault' => [
                /**
                 * Enable the HashiCorp Vault provider
                 * Uses REST API directly - no additional dependencies required
                 */
                'enabled' => false,
                'host' => env('VAULT_ADDR', 'http://127.0.0.1:8200'),
                'token' => env('VAULT_TOKEN'),
                /**
                 * Vault namespace (Enterprise feature, optional)
                 */
                'namespace' => env('VAULT_NAMESPACE'),
                /**
                 * KV secrets engine mount path
                 */
                'engine' => env('VAULT_ENGINE', 'secret'),
                /**
                 * Base path within the engine to read secrets from
                 */
                'path' => env('VAULT_PATH', ''),
                /**
                 * KV engine version (1 or 2)
                 */
                'version' => env('VAULT_KV_VERSION', 2),
                /**
                 * `*` will recursively grab all secrets at the path,
                 * or specify an array of specific secret paths
                 */
                'keys' => ['*'],
            ],
            'azure' => [
                /**
                 * Enable the Azure Key Vault provider
                 * Uses REST API directly - no additional dependencies required
                 *
                 * Authentication (in order of precedence):
                 * 1. Direct access_token
                 * 2. Managed Identity (auto-detected in Azure environments)
                 * 3. Client credentials (tenant_id, client_id, client_secret)
                 */
                'enabled' => false,
                'vault_url' => env('AZURE_VAULT_URL'), // https://my-vault.vault.azure.net
                /**
                 * Option 1: Direct access token (for testing or short-lived tokens)
                 */
                'access_token' => env('AZURE_VAULT_ACCESS_TOKEN'),
                /**
                 * Option 2: Client credentials for service principal authentication
                 */
                'tenant_id' => env('AZURE_TENANT_ID'),
                'client_id' => env('AZURE_CLIENT_ID'),
                'client_secret' => env('AZURE_CLIENT_SECRET'),
                /**
                 * `*` will grab all secrets, or specify an array of secret names
                 */
                'keys' => ['*'],
            ],
            'google' => [
                /**
                 * Enable the Google Cloud Secret Manager provider
                 * Uses REST API directly - no additional dependencies required
                 *
                 * Authentication (in order of precedence):
                 * 1. Direct access_token
                 * 2. Application Default Credentials (auto-detected in GCP environments)
                 */
                'enabled' => false,
                'project_id' => env('GOOGLE_CLOUD_PROJECT'),
                /**
                 * Direct access token (for testing or when running outside GCP)
                 * When running on GCE, Cloud Run, GKE, or Cloud Functions,
                 * leave this empty to use Application Default Credentials
                 */
                'access_token' => env('GOOGLE_SECRET_MANAGER_TOKEN'),
                /**
                 * `*` will grab all secrets, or specify an array of secret names
                 */
                'keys' => ['*'],
            ],
        ],
    ],

    /**
     * Specify the regexes to load
     * You can use a wildcard (*) to load all regexes in all `custom_regex_namespaces` and the default core regexes.
     * Otherwise, specify the regexes you want to load either by qualified class name or by unqualified (base) class name,
     * which will then search the `custom_regex_namespaces` and the default core regexes for a match.
     */
    'regex_loader' => ['*'],

    /**
     * Specify regex patterns to exclude from loading when using the regex loader
     * This allows fine-grained control over which regex patterns are loaded, especially useful when using wildcard (*) in regex_loader
     *
     * You can exclude patterns using any of these formats:
     * - Fully qualified class name (e.g., 'YorCreative\Scrubber\RegexCollection\GoogleApi')
     * - Base class name (e.g., 'GoogleApi', 'EmailAddress')
     * - Pattern constant from RegexCollection (e.g., RegexCollection::$GOOGLE_API)
     * - Custom namespace class (e.g., 'App\Scrubber\RegexCollection\HerokuApiKey')
     *
     * Example:
     * [
     *     'GoogleApi',
     *     'YorCreative\Scrubber\RegexCollection\EmailAddress',
     *     RegexCollection::$HEROKU_API_KEY,
     *     'App\Scrubber\RegexCollection\HerokuApiKey'
     * ]
     */
    'exclude_regex' => [],

    /**
     * Specify namespaces from which regexes will be loaded when using the wildcard (*)
     * for the regex_loader or where you use unqualified class names.
     */
    'custom_regex_namespaces' => [
        'App\\Scrubber\\RegexCollection',
    ],

    /**
     * Specify config keys for which the values will be scrubbed
     * You should use the dot notation to specify the keys
     * You can use wildcards (*) to match multiple keys
     *
     *  - 'database.connections.*.password'
     *  - 'app.secrets.*'
     *  - 'app.some.nested.key'
     */
    'config_loader' => [
        '*token',
        '*key',
        '*secret',
        '*password',
    ],

    /**
     * Minimum character length for config values to be treated as scrubbable.
     * Values shorter than this will be ignored to prevent overly aggressive
     * scrubbing (e.g., Livewire's release_token defaults to 'a').
     */
    'config_loader_min_length' => 4,

    /**
     * Config key patterns to exclude from scrubbing.
     * Supports wildcards (*) via Str::is().
     *
     *  - 'livewire.release_token'
     *  - 'livewire.*'
     */
    'config_loader_exclusions' => [
        'cache.stores.session.key', // "_cache" in Laravel 13, not a secret
    ],

    /**
     * How many array entries, at any depth, one call scrubs before a further
     * array or object is replaced with "[item limit reached]". It bounds the
     * work a graph of shared objects can stand for. Strings and numbers are
     * always kept, and exceptions up to a limit of their own. 0 removes the
     * limit.
     */
    'max_items' => 100000,

    /**
     * The log channels to scrub:
     *  - false: none (the default)
     *  - ['*']: every channel in config/logging.php
     *  - ['single', 'papertrail']: only the named channels
     * The tap is added after a channel's existing taps, which keep running.
     */
    'tap_channels' => false,

    'events' => [
        'enabled' => false,
    ],
];
