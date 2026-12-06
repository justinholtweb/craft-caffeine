<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use JustinHoltWeb\Caffeine\Database\Tables;

/**
 * Records which site each artifact version was compiled for, for indexes that publish one
 * artifact per site.
 *
 * Named exactly as it is in Caffeine 5.4, so a site upgraded from there already has it logged as
 * applied. Idempotent regardless: the install migration creates the column on a fresh install.
 *
 * Existing rows are left null, which is what an artifact holding every site is, so nothing
 * already published changes meaning.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable(Tables::ARTIFACTS) || Schema::hasColumn(Tables::ARTIFACTS, 'siteId')) {
            return;
        }

        Schema::table(Tables::ARTIFACTS, function (Blueprint $table) {
            $table->integer('siteId')->nullable()->after('indexUid');
            $table->index(['indexUid', 'siteId', 'status']);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable(Tables::ARTIFACTS) || ! Schema::hasColumn(Tables::ARTIFACTS, 'siteId')) {
            return;
        }

        Schema::table(Tables::ARTIFACTS, function (Blueprint $table) {
            $table->dropIndex(['indexUid', 'siteId', 'status']);
            $table->dropColumn('siteId');
        });
    }
};
