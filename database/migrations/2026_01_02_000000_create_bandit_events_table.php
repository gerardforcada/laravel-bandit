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
        Schema::connection($this->getConnection())->create('bandit_events', function (Blueprint $table) {
            $table->id();
            $table->string('experiment', 100);
            $table->string('variant', 100);
            $table->string('segment', 100);
            $table->string('type', 20);
            $table->double('value');
            $table->unsignedBigInteger('created_at');
            $table->index(['experiment', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('bandit_events');
    }
};
