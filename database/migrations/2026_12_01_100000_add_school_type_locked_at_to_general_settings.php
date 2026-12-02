<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * When the school type was deliberately chosen, and therefore closed.
     *
     * school_type carries a default, so every deployment has a value from the
     * moment it is installed and the column alone cannot say whether anybody
     * meant it. Null here means nobody has chosen yet and the setting is still
     * open; a timestamp means someone did, and it is closed.
     *
     * It closes on the first deliberate save rather than on the first invoice.
     * By the time an invoice exists a school has usually built its curriculum,
     * and subjects are stamped with the programme they belong to - so flipping
     * after that leaves a tertiary curriculum invisible to the basic-education
     * screens, with no invoice involved and nothing to warn anyone. The damage
     * starts earlier than the billing does.
     *
     * Existing deployments are left open. Locking them here would trap whoever
     * is mid-setup today, and they close themselves the next time the setting
     * is saved on purpose.
     */
    public function up(): void
    {
        if (Schema::hasColumn('sm_general_settings', 'school_type_locked_at')) {
            return;
        }

        Schema::table('sm_general_settings', function (Blueprint $table) {
            $table->timestamp('school_type_locked_at')->nullable()->after('school_type');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('sm_general_settings', function (Blueprint $table) {
            $table->dropColumn('school_type_locked_at');
        });
    }
};
