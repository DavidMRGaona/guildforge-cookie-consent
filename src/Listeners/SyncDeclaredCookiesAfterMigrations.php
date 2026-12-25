<?php

declare(strict_types=1);

namespace Modules\CookieConsent\Listeners;

use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\NoPendingMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\CookieConsent\Application\Services\DeclaredCookieSynchronizerInterface;
use Throwable;

final readonly class SyncDeclaredCookiesAfterMigrations
{
    public function __construct(
        private Container $container,
    ) {}

    /**
     * Handles MigrationsEnded and NoPendingMigrations. A failing sync must never break migrate.
     */
    public function handle(MigrationsEnded|NoPendingMigrations $event): void
    {
        // Rollbacks and --pretend runs must not write anything
        if ($event->method !== 'up') {
            return;
        }

        if ($event instanceof MigrationsEnded && ($event->options['pretend'] ?? false)) {
            return;
        }

        try {
            // A savepoint when migrate runs inside a transaction: on PostgreSQL a failed statement
            // would otherwise leave that whole transaction aborted
            DB::transaction(
                // Resolved here, not injected: building the synchronizer builds the registry, which runs
                // the declaration callbacks of every module. They may throw, and they may read tables that
                // are not there yet, so they stay inside the savepoint too
                fn (): int => $this->container->make(DeclaredCookieSynchronizerInterface::class)->sync());
        } catch (Throwable $e) {
            Log::error('Syncing declared cookies after migrations failed', [
                'exception' => $e->getMessage(),
            ]);
        }
    }
}
