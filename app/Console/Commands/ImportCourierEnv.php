<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Services\CourierManager;
use Illuminate\Console\Command;

/**
 * One-off helper for the move from server-wide courier keys (.env) to
 * per-seller keys (Settings → Couriers): copies the keys that are still in
 * .env into ONE chosen seller's account.
 *
 * Deliberately a manual command and not a migration — migrations run on
 * every deploy, and silently handing a shared set of keys to "some" seller
 * is exactly what the per-seller change exists to stop.
 */
class ImportCourierEnv extends Command
{
    protected $signature = 'couriers:import-env
                            {business : ID of the business that should receive the .env courier keys}
                            {--force : Overwrite courier settings that business has already saved}';

    protected $description = 'Copy the old server-wide STEADFAST_/PATHAO_/REDX_ .env keys into one seller\'s account';

    public function handle(): int
    {
        $business = Business::find($this->argument('business'));

        if (!$business) {
            $this->error('No business with ID ' . $this->argument('business') . '.');
            return self::FAILURE;
        }

        $legacy = config('services.legacy_courier_env', []);
        $all    = $business->courier_credentials ?? [];
        $copied = [];

        foreach (CourierManager::names() as $courier) {
            // Keep only the values that are actually set in .env
            $values = collect($legacy[$courier] ?? [])
                ->reject(fn($v) => $v === null || $v === '')
                ->all();

            // test_mode alone isn't credentials worth importing
            $hasKeys = collect($values)->except('test_mode')->isNotEmpty();

            if (!$hasKeys) {
                $this->line("  {$courier}: nothing in .env — skipped");
                continue;
            }

            if (!empty($all[$courier]) && !$this->option('force')) {
                $this->warn("  {$courier}: this business already has saved settings — skipped (use --force to overwrite)");
                continue;
            }

            if (isset($values['test_mode'])) {
                $values['test_mode'] = filter_var($values['test_mode'], FILTER_VALIDATE_BOOLEAN);
            }
            // .env IDs arrive as strings/ints; store them uniformly as strings
            foreach ($values as $k => $v) {
                if ($k !== 'test_mode') {
                    $values[$k] = (string) $v;
                }
            }

            $all[$courier] = $values;
            $complete      = CourierManager::isComplete($courier, $values) ? 'complete' : 'INCOMPLETE — finish it in Settings';
            $mode          = !empty($values['test_mode']) ? 'test mode ON' : 'live';
            $copied[]      = $courier;
            $this->info("  {$courier}: copied ({$complete}, {$mode})");
        }

        if ($copied === []) {
            $this->line('Nothing to import.');
            return self::SUCCESS;
        }

        $business->courier_credentials = $all;
        $business->save();

        $this->newLine();
        $this->info("Saved to business #{$business->id} ({$business->name}), encrypted.");
        $this->line('You can now remove the STEADFAST_/PATHAO_/REDX_ credential variables from .env.');

        return self::SUCCESS;
    }
}
