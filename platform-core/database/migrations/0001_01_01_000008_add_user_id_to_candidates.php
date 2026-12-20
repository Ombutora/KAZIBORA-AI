<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gives every candidate an owner: the employer who uploaded the CV.
 * Employers only see, and score against their jobs, their own candidates.
 * Nullable because rows created outside the platform (the PHP CV processor) have no owner;
 * those rows are not visible to any employer.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('candidates', 'user_id')) {
            Schema::table('candidates', function (Blueprint $table) {
                $table->foreignId('user_id')->nullable()->after('id')
                    ->constrained('users')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('candidates', 'user_id')) {
            Schema::table('candidates', function (Blueprint $table) {
                $table->dropConstrainedForeignId('user_id');
            });
        }
    }
};
