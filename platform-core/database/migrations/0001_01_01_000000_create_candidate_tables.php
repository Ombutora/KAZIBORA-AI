<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Candidate profile tables and the Kenyan institutions list.
 *
 * These used to be created by database/01_schema.sql and 02_institutions.sql when MariaDB first
 * started; the migrations are now the only schema. Each table is created only if it is missing,
 * so a database that the old SQL files already set up is left as it is.
 *
 * Candidate IDs are signed INT, as the SQL files made them: match_scores.candidate_id matches
 * that type, and MariaDB/MySQL refuse a foreign key between different integer types.
 */
return new class extends Migration
{
    private const KENYAN_INSTITUTIONS = [
        'University of Nairobi', 'Kenyatta University', 'Strathmore University',
        'Jomo Kenyatta University of Agriculture and Technology', 'JKUAT', 'Moi University',
        'Egerton University', 'Maseno University', 'Kenya Medical Training College', 'KMTC',
        'United States International University Africa', 'USIU', 'Mount Kenya University', 'MKU',
        'KASNEB', 'Kenya School of Law', 'KSL', 'Kenya Institute of Management', 'KIM',
        'Dedan Kimathi University of Technology', 'DeKUT', 'Technical University of Kenya', 'TUK',
        'Multimedia University of Kenya', 'MMU', 'Chuka University', 'Kisii University',
        'Masinde Muliro University of Science and Technology', 'MMUST', 'Pwani University',
        'Catholic University of Eastern Africa', 'CUEA', 'Daystar University', 'Kabarak University',
        'Pan Africa Christian University', 'PAC', "St. Paul's University", 'Zetech University',
        'Riara University', 'KCA University', 'Meru University of Science and Technology',
        'Karatina University', "Murang'a University of Technology", 'Machakos University',
        'Co-operative University of Kenya', 'Taita Taveta University', 'University of Eldoret',
        'Garissa University', 'Kibabii University', 'Rongo University', 'Bomet University College',
        'Alupe University', 'Turkana University College', 'Kenya Utalii College',
        'Kenya Water Institute', 'KEWI', 'Rift Valley Institute of Science and Technology', 'RVIST',
    ];

    public function up(): void
    {
        // Read by the NLP service to flag Kenyan institutions in parsed CVs.
        if (!Schema::hasTable('kenyan_institutions')) {
            Schema::create('kenyan_institutions', function (Blueprint $table) {
                $table->integer('id', true);
                $table->string('name')->unique();
            });
        }

        DB::table('kenyan_institutions')->insertOrIgnore(
            array_map(fn (string $name) => ['name' => $name], self::KENYAN_INSTITUTIONS)
        );

        if (!Schema::hasTable('candidates')) {
            Schema::create('candidates', function (Blueprint $table) {
                $table->integer('id', true);
                $table->string('name')->nullable();
                $table->string('email')->nullable();
                $table->string('phone', 50)->nullable();
                $table->string('original_file_path', 500);
                $table->enum('status', ['pending', 'processing', 'completed', 'failed'])->default('pending');
                $table->timestamp('created_at')->useCurrent();
                $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();
            });
        }

        if (!Schema::hasTable('skills')) {
            Schema::create('skills', function (Blueprint $table) {
                $table->integer('id', true);
                $table->integer('candidate_id')->nullable();
                $table->string('skill_name');
                $table->foreign('candidate_id')->references('id')->on('candidates')->cascadeOnDelete();
            });
        }

        if (!Schema::hasTable('education')) {
            Schema::create('education', function (Blueprint $table) {
                $table->integer('id', true);
                $table->integer('candidate_id')->nullable();
                $table->string('institution_name')->nullable();
                $table->boolean('is_kenyan_institution')->default(false);
                $table->string('degree')->nullable();
                $table->integer('graduation_year')->nullable();
                $table->foreign('candidate_id')->references('id')->on('candidates')->cascadeOnDelete();
            });
        }

        if (!Schema::hasTable('experience')) {
            Schema::create('experience', function (Blueprint $table) {
                $table->integer('id', true);
                $table->integer('candidate_id')->nullable();
                $table->string('company_name')->nullable();
                $table->string('job_title')->nullable();
                $table->decimal('years_of_experience', 4, 2)->nullable();
                $table->foreign('candidate_id')->references('id')->on('candidates')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('experience');
        Schema::dropIfExists('education');
        Schema::dropIfExists('skills');
        Schema::dropIfExists('candidates');
        Schema::dropIfExists('kenyan_institutions');
    }
};
