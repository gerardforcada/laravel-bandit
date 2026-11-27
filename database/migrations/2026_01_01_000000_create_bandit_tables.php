<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('bandit.connection');
    }

    public function up(): void
    {
        Schema::connection($this->getConnection())->create('bandit_stats', function (Blueprint $table) {
            $table->id();
            $table->string('experiment', 100);
            $table->string('segment', 100);
            $table->string('variant', 100);
            $table->unsignedBigInteger('bucket');
            $table->unsignedBigInteger('impressions')->default(0);
            $table->unsignedBigInteger('rewards')->default(0);
            $table->double('reward_sum')->default(0);
            $table->double('reward_squares')->default(0);
            $table->unique(['experiment', 'segment', 'variant', 'bucket']);
        });

        Schema::connection($this->getConnection())->create('bandit_snapshots', function (Blueprint $table) {
            $table->string('experiment', 100)->primary();
            $table->longText('snapshot');
            $table->unsignedBigInteger('updated_at');
        });

        Schema::connection($this->getConnection())->create('bandit_experiments', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->boolean('enabled')->default(true);
            $table->json('definition');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('bandit_experiments');
        Schema::connection($this->getConnection())->dropIfExists('bandit_snapshots');
        Schema::connection($this->getConnection())->dropIfExists('bandit_stats');
    }
};
