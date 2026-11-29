<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Share link guests signed in through the API (the Android app): the verified email and name,
     * tied to the owner and to the share link they signed in on. Their API tokens hang off this row.
     */
    public function up(): void
    {
        Schema::create('share_guests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('share_token_hash', 64);
            $table->string('email');
            $table->string('name', 100);
            $table->timestamps();

            $table->unique(['user_id', 'email', 'share_token_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('share_guests');
    }
};
