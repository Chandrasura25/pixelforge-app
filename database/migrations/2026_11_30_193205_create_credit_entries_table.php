<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An append-only ledger. A user's balance is the sum of their entries.
        //   purchase  +amount   "Buy credits"
        //   hold      -max      reserved when a generation is submitted (its worst-case price)
        //   release   +max      the hold given back once the generation is final
        //   charge    -actual   what the succeeded generation really cost the user
        Schema::create('credit_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('generation_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('type');
            $table->bigInteger('amount_nanos');
            $table->timestamps();

            // One hold, one release and one charge per generation, enforced by the database.
            $table->unique(['generation_id', 'type']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_entries');
    }
};
