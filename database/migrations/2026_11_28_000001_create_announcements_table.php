<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('announcements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title', 180);
            $table->string('category', 20)->default('Aviso');
            $table->text('content');
            $table->string('image_path')->nullable();
            $table->date('event_date')->nullable();
            $table->string('location', 180)->nullable();
            $table->boolean('is_featured')->default(false);
            $table->dateTime('published_at');
            $table->date('expires_at')->nullable();
            $table->timestamps();

            $table->index(['published_at', 'is_featured']);
            $table->index('category');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcements');
    }
};
