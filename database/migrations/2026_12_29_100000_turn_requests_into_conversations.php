<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Print requests get a conversation like suggestions have, with every file sent for them. The single
     * `reply` becomes the first message. Both keep whether the requester has something unread, and whether each
     * side was already emailed about what they have not read yet.
     */
    public function up(): void
    {
        Schema::create('print_request_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('print_request_id')->constrained()->cascadeOnDelete();
            $table->boolean('from_owner');
            $table->text('body')->nullable();
            $table->timestamps();

            $table->index(['print_request_id', 'created_at']);
        });

        Schema::create('print_request_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('print_request_id')->constrained()->cascadeOnDelete();
            // Null for the file the request itself was sent with.
            $table->foreignId('print_request_message_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('path');
            $table->string('original_name')->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->timestamps();
        });

        foreach (['print_requests', 'suggestions'] as $conversations) {
            Schema::table($conversations, function (Blueprint $table) {
                $table->boolean('requester_unread')->default(false);
                $table->boolean('owner_emailed')->default(false);
                $table->boolean('requester_emailed')->default(false);
            });
        }

        DB::table('print_requests')->whereNotNull('stl_path')->orderBy('id')->each(function (object $request): void {
            DB::table('print_request_files')->insert([
                'print_request_id' => $request->id,
                'path' => $request->stl_path,
                'original_name' => $request->stl_original_name,
                'size' => $request->stl_size,
                'created_at' => $request->created_at,
                'updated_at' => $request->created_at,
            ]);
        });

        // When the reply was written was never kept; the last change to the request is the closest.
        DB::table('print_requests')->whereNotNull('reply')->orderBy('id')->each(function (object $request): void {
            DB::table('print_request_messages')->insert([
                'print_request_id' => $request->id,
                'from_owner' => true,
                'body' => $request->reply,
                'created_at' => $request->updated_at,
                'updated_at' => $request->updated_at,
            ]);
        });

        Schema::table('print_requests', function (Blueprint $table) {
            $table->dropColumn('reply');
        });
    }

    public function down(): void
    {
        Schema::table('print_requests', function (Blueprint $table) {
            $table->text('reply')->nullable();
        });

        // In order, so the owner's last message ends up as the reply.
        DB::table('print_request_messages')->where('from_owner', true)->orderBy('id')->each(function (object $message): void {
            DB::table('print_requests')->where('id', $message->print_request_id)->update(['reply' => $message->body]);
        });

        foreach (['print_requests', 'suggestions'] as $conversations) {
            Schema::table($conversations, function (Blueprint $table) {
                $table->dropColumn(['requester_unread', 'owner_emailed', 'requester_emailed']);
            });
        }

        Schema::dropIfExists('print_request_files');
        Schema::dropIfExists('print_request_messages');
    }
};
