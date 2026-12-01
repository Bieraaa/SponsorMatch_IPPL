<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Fitur postingan dihapus total: tabel `post` beserta datanya tidak
     * dipakai lagi oleh aplikasi.
     */
    public function up(): void
    {
        Schema::dropIfExists('post');
    }

    /**
     * Kembalikan struktur tabel seperti semula (tanpa data).
     */
    public function down(): void
    {
        if (Schema::hasTable('post')) {
            return;
        }

        Schema::create('post', function (Blueprint $table): void {
            $table->increments('idPost');
            $table->unsignedBigInteger('idUser');
            $table->text('description');
            $table->string('imagePath', 255)->nullable();
            $table->timestamp('deleteAt')->nullable();
            $table->timestamp('createdAt')->nullable();
            $table->timestamp('updateAt')->nullable();

            $table->index('idUser', 'post_user_index');
            $table->foreign('idUser')->references('id')->on('users')->cascadeOnDelete();
        });
    }
};
