<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Match scores table — stores AI matching results from the matcher service.
 * Each row represents one candidate scored against one job posting.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('match_scores', function (Blueprint $table) {
            $table->id();
            // candidates.id is a signed INT (migration 0001_01_01_000000), so this column must be too:
            // MariaDB/MySQL refuse a foreign key between different integer types.
            $table->integer('candidate_id');
            $table->foreign('candidate_id')->references('id')->on('candidates')->onDelete('cascade');
            $table->unsignedBigInteger('job_id');
            $table->foreign('job_id')->references('id')->on('job_postings')->onDelete('cascade');

            // Score components (0.0 to 1.0 scale)
            $table->decimal('overall_score', 6, 4)->default(0);
            $table->decimal('semantic_score', 6, 4)->default(0);
            $table->decimal('skills_score', 6, 4)->default(0);
            $table->decimal('experience_score', 6, 4)->default(0);
            $table->decimal('education_score', 6, 4)->default(0);

            // Breakdown details
            $table->json('matched_skills')->nullable();
            $table->json('missing_skills')->nullable();
            $table->json('explanation')->nullable();

            $table->timestamps();

            // Each candidate can only have one score per job
            $table->unique(['candidate_id', 'job_id']);
            
            // Index for fast ranked queries
            $table->index(['job_id', 'overall_score']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('match_scores');
    }
};
