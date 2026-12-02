<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Records which programme each graduation belongs to.
 *
 * A graduation row says a student finished something; it never said what. The rule
 * that guards masteral admission needs to know, so until now it inferred the answer
 * from the student's CURRENT programme: "they have graduated, and they are presently
 * in an undergraduate programme, therefore they graduated from an undergraduate one."
 *
 * That inference held only while undergraduate and graduate were the only two kinds
 * of programme. Once a student may freely take a vocational or associate programme,
 * it breaks in both directions:
 *
 *   A student finishes BS Information Technology, then takes a short vocational
 *   course. Their current programme is now vocational, so a masteral application is
 *   REFUSED - though they hold the bachelor's degree the rule asks for.
 *
 *   A student finishes a vocational programme, then enrols in a bachelor's. They
 *   have a graduation row and their current programme is undergraduate, so a
 *   masteral application is ALLOWED - though they have never finished a degree.
 *
 * The second is the one that matters: it admits someone to a master's programme on
 * the strength of a certificate. Neither is reachable today, which is exactly why
 * this goes in with the new categories rather than after them.
 *
 * Existing rows are backfilled from the student's present programme. That is the
 * same inference as before, so it is no more wrong than what it replaces - and for
 * every graduation recorded before vocational programmes existed, it is right.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('graduates', 'course_id')) {
            return;
        }

        Schema::table('graduates', function (Blueprint $table) {
            $table->unsignedInteger('course_id')->nullable()->after('student_id');
        });

        /* Best effort, and deliberately only where it can be known. A graduation
           whose student has since been unassigned stays null, and the guard treats
           null as "not an undergraduate degree" rather than guessing. */
        DB::statement('UPDATE `graduates` g
                       JOIN `sm_students` s ON s.id = g.student_id
                       SET g.course_id = s.course_id
                       WHERE g.course_id IS NULL
                         AND s.course_id IS NOT NULL');
    }

    public function down(): void
    {
        if (!Schema::hasColumn('graduates', 'course_id')) {
            return;
        }

        Schema::table('graduates', function (Blueprint $table) {
            $table->dropColumn('course_id');
        });
    }
};
