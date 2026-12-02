<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Read or change the school type from the server.
 *
 * The screen closes this setting the first time it is chosen, because subjects
 * are stamped with the programme they belong to and invoices are priced by it:
 * changing it afterwards orphans the curriculum and misreads every charge.
 *
 * That is the right default and the wrong absolute. A setup caught in its first
 * week, or a migration between models, is a real thing to need - so there is a
 * way, and it is here: on the server, deliberate, logged, and not one click away
 * from an administrator who was looking for a different setting.
 */
class SetSchoolType extends Command
{
    protected $signature = 'iskoolify:school-type
                            {type? : basic_ed or tertiary; omit to read the current value}
                            {--school=1 : which school, for a multi-school install}
                            {--force : change it even though it has been locked}';

    protected $description = 'Show or change the school type (basic_ed / tertiary)';

    public function handle()
    {
        $schoolId = (int) $this->option('school');

        $row = DB::table('sm_general_settings')->where('school_id', $schoolId)->first();

        if (!$row) {
            $this->error("No settings row for school {$schoolId}.");

            return self::FAILURE;
        }

        $current = $row->school_type ?: 'tertiary';
        $lockedAt = $row->school_type_locked_at ?? null;

        // No argument: report and stop. Reading should never be able to change.
        if (!$this->argument('type')) {
            $this->line("School {$schoolId}: <info>{$current}</info>");
            $this->line($lockedAt ? "Locked since {$lockedAt}" : 'Not locked - still open to change');

            return self::SUCCESS;
        }

        $type = $this->argument('type');

        if (!in_array($type, ['basic_ed', 'tertiary'], true)) {
            $this->error('Type must be basic_ed or tertiary.');

            return self::FAILURE;
        }

        if ($type === $current) {
            $this->line("Already <info>{$current}</info>. Nothing to do.");

            return self::SUCCESS;
        }

        if ($lockedAt && !$this->option('force')) {
            $this->error("Locked since {$lockedAt}. Pass --force if you mean it.");
            $this->newLine();
            $this->warn('Changing it will leave any curriculum built under ' . $current);
            $this->warn('invisible to the ' . $type . ' screens, and every invoice already');
            $this->warn('raised will be read under the wrong pricing model.');

            return self::FAILURE;
        }

        /* Said out loud before it happens, with the counts that make it real.
           "47 invoices" argues better than a sentence about invoices does. */
        $invoices = DB::table('fm_fees_invoices')->where('school_id', $schoolId)->count();
        $students = DB::table('sm_students')->where('school_id', $schoolId)->count();

        $this->newLine();
        $this->warn("About to change school {$schoolId} from {$current} to {$type}.");
        $this->line("  students: {$students}");
        $this->line("  invoices: {$invoices}");
        $this->newLine();

        if ($invoices > 0) {
            $this->error('Those invoices were priced under ' . $current . ' and nothing translates them.');
        }

        if (!$this->confirm('Change it?', false)) {
            $this->line('Left alone.');

            return self::SUCCESS;
        }

        DB::table('sm_general_settings')->where('school_id', $schoolId)->update([
            'school_type' => $type,
            'school_type_locked_at' => now(),
            'updated_at' => now(),
        ]);

        /* The sidebar is a cached build of the permissions table and the menus
           differ by type, so it has to be dropped or the old ones stay. */
        DB::table('sidebars')->truncate();

        Log::warning('School type changed', [
            'school_id' => $schoolId,
            'from' => $current,
            'to' => $type,
            'invoices_at_the_time' => $invoices,
            'forced' => (bool) $this->option('force'),
        ]);

        $this->newLine();
        $this->info("School {$schoolId} is now {$type}.");
        $this->warn('Everyone signed in must log out and back in: the setting is held in the session.');

        return self::SUCCESS;
    }
}
