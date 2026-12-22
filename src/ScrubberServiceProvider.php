<?php

namespace YorCreative\Scrubber;

use GuzzleHttp\Client;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;
use YorCreative\Scrubber\Clients\AwsSecretsManagerClient;
use YorCreative\Scrubber\Clients\AzureKeyVaultClient;
use YorCreative\Scrubber\Clients\GitLabClient;
use YorCreative\Scrubber\Clients\GoogleSecretManagerClient;
use YorCreative\Scrubber\Clients\VaultClient;
use YorCreative\Scrubber\Commands\MakeRegexClass;
use YorCreative\Scrubber\Commands\ValidateRegex;
use YorCreative\Scrubber\Exceptions\SecretProviderException;
use YorCreative\Scrubber\Repositories\RegexRepository;
use YorCreative\Scrubber\Services\SecretService;
use YorCreative\Scrubber\Strategies\ContentProcessingStrategy\ContentProcessingStrategy;
use YorCreative\Scrubber\Strategies\ContentProcessingStrategy\Handlers\ArrayContentHandler;
use YorCreative\Scrubber\Strategies\ContentProcessingStrategy\Handlers\LogRecordContentHandler;
use YorCreative\Scrubber\Strategies\ContentProcessingStrategy\Handlers\StringContentHandler;
use YorCreative\Scrubber\Strategies\RegexLoader\Loaders\ConfigLoader;
use YorCreative\Scrubber\Strategies\RegexLoader\Loaders\SecretLoader;
use YorCreative\Scrubber\Strategies\RegexLoader\Loaders\SpecificRegex;
use YorCreative\Scrubber\Strategies\RegexLoader\Loaders\WildcardRegex;
use YorCreative\Scrubber\Strategies\RegexLoader\RegexLoaderStrategy;
use YorCreative\Scrubber\Strategies\TapLoader\Loaders\MultipleChannel;
use YorCreative\Scrubber\Strategies\TapLoader\Loaders\SpecificChannel;
use YorCreative\Scrubber\Strategies\TapLoader\Loaders\WildCardChannel;
use YorCreative\Scrubber\Strategies\TapLoader\TapLoaderStrategy;
use YorCreative\Scrubber\Support\ScrubberState;

class ScrubberServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__, 1).'/config/scrubber.php', 'scrubber');

        // Statistics and event context last one request or job: a queue
        // worker forgets scoped instances before each job, Octane on each
        // request.
        $this->app->scoped(ScrubberState::class);

        $this->commands([
            MakeRegexClass::class,
            ValidateRegex::class,
        ]);

        $this->publishes([
            dirname(__DIR__, 1).'/config' => base_path('config'),
        ]);
    }

    public function boot(): void
    {
        if (Config::get('scrubber.secret_manager.enabled')) {
            if (Config::get('scrubber.secret_manager.providers.gitlab.enabled')) {
                $this->app->singleton(GitLabClient::class, function () {
                    // Otherwise the token goes to the default host for nothing.
                    if ((string) Config::get('scrubber.secret_manager.providers.gitlab.project_id') === '') {
                        throw SecretProviderException::failure('gitlab', 'project not configured');
                    }

                    return new GitLabClient(new Client([
                        'base_uri' => Config::get('scrubber.secret_manager.providers.gitlab.host'),
                        'timeout' => 30,
                        'connect_timeout' => 10,
                        'headers' => [
                            'accept' => 'application/json',
                            'content_type' => 'application/json',
                            'authorization' => 'bearer '.Config::get('scrubber.secret_manager.providers.gitlab.token'),
                        ],
                    ]));
                });
            }

            if (Config::get('scrubber.secret_manager.providers.aws.enabled')) {
                $this->app->singleton(AwsSecretsManagerClient::class, function () {
                    return new AwsSecretsManagerClient;
                });
            }

            if (Config::get('scrubber.secret_manager.providers.vault.enabled')) {
                $this->app->singleton(VaultClient::class, function () {
                    return new VaultClient;
                });
            }

            if (Config::get('scrubber.secret_manager.providers.azure.enabled')) {
                // Holds an access token, which expires: a worker needs a new
                // one for each job. So does the Google client.
                $this->app->scoped(AzureKeyVaultClient::class, function () {
                    return new AzureKeyVaultClient;
                });
            }

            if (Config::get('scrubber.secret_manager.providers.google.enabled')) {
                $this->app->scoped(GoogleSecretManagerClient::class, function () {
                    return new GoogleSecretManagerClient;
                });
            }
        }

        $this->app->singleton(RegexLoaderStrategy::class, function () {
            $regexLoaderStrategy = new RegexLoaderStrategy;
            $regexLoaderStrategy->setLoader(new WildcardRegex);
            $regexLoaderStrategy->setLoader(new SpecificRegex);
            $regexLoaderStrategy->setLoader(new SecretLoader);
            $regexLoaderStrategy->setLoader(new ConfigLoader);

            return $regexLoaderStrategy;
        });

        $this->app->singleton(TapLoaderStrategy::class, function () {
            $tapLoaderStrategy = new TapLoaderStrategy;
            $tapLoaderStrategy->setLoader(new WildCardChannel);
            $tapLoaderStrategy->setLoader(new SpecificChannel);
            $tapLoaderStrategy->setLoader(new MultipleChannel);

            return $tapLoaderStrategy;
        });

        $this->app->make(TapLoaderStrategy::class)->load($this->app->make('config'));

        $this->app->scoped(RegexRepository::class, function ($app) {
            try {
                return new RegexRepository($app->make(RegexLoaderStrategy::class)->load());
            } catch (\Throwable $e) {
                // Something logged while secrets were loading built and cached
                // a nested repository without them (see SecretLoader::$loading).
                // Don't let it outlive this failed build: the next use must
                // retry, not scrub with secrets missing.
                $app->forgetInstance(RegexRepository::class);

                // Nor may the warnings held during this build: there is no
                // complete repository to scrub them with, and left in place
                // they would be logged by a later build -- in a long-lived
                // worker, during another request.
                SecretService::discardWarnings();

                throw $e;
            }
        });

        // The container caches the repository before firing this, so the
        // held warnings are scrubbed with every secret it loaded.
        $this->app->afterResolving(RegexRepository::class, fn () => SecretService::flushWarnings());

        $this->app->singleton(ContentProcessingStrategy::class, function () {
            $contentProcessingStrategy = new ContentProcessingStrategy;

            $contentProcessingStrategy->setHandler(new StringContentHandler);
            $contentProcessingStrategy->setHandler(new ArrayContentHandler);
            $contentProcessingStrategy->setHandler(new LogRecordContentHandler);

            return $contentProcessingStrategy;
        });
    }
}
