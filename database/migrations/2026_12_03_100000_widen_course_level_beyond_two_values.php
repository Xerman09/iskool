<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Turns courses.level from a two-value enum into a plain string.
 *
 * The column was enum('undergraduate','graduate') because, at the time, those were
 * the only two kinds of programme and an enum is the tightest way to say so. Adding
 * vocational and associate proves the premise wrong: the set is open, not closed,
 * and every future category would otherwise cost an ALTER on a table that is read
 * on every Programs, Assign Program and billing screen.
 *
 * So the list moves to one place in PHP - Course::levels() - which the validator,
 * both dropdowns and the badges all read. The database stops being the authority on
 * which categories exist, because it was never the place that knew.
 *
 * Nothing is lost by widening: every existing value is still valid, and the default
 * is unchanged. CourseRequest is what refuses a value that is not on the list, and
 * it refused anything off-list before this too.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE `courses`
                       MODIFY `level` VARCHAR(20) NOT NULL DEFAULT 'undergraduate'");
    }

    public function down(): void
    {
        /* An enum cannot hold the new categories, so anything already saved as
           vocational or associate has to land somewhere first. Undergraduate is
           the honest choice: it is the default, and the alternative is an ALTER
           that fails or silently empties those rows. */
        DB::table('courses')
            ->whereNotIn('level', ['undergraduate', 'graduate'])
            ->update(['level' => 'undergraduate']);

        DB::statement("ALTER TABLE `courses`
                       MODIFY `level` ENUM('undergraduate','graduate') NOT NULL DEFAULT 'undergraduate'");
    }
};
