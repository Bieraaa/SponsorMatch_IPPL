<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Konfirmasi bentuk bantuan sponsor + bukti penyaluran.
 *
 * Satu baris = satu konfirmasi untuk satu tracking pipeline. Bentuk
 * bantuan mengikuti kebutuhan proposal:
 *   - Dana   → `amount` (nominal bantuan)
 *   - Barang → `item_name` (nama barang)
 *   - Jasa   → `service_form` (bentuk jasa, mis. diskon)
 *
 * Bukti transfer / berita serah terima / bukti jasa disimpan pada
 * `proof_path` dan baru boleh diunggah SETELAH konfirmasi tersimpan.
 *
 * Sama seperti migration domain lain, tabel hanya dibuat bila belum ada
 * supaya database MySQL yang berasal dari ERD tidak tersentuh.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('support_confirmations')) {
            return;
        }

        Schema::create('support_confirmations', function (Blueprint $table) {
            $table->increments('idSupportConfirmation');
            // `trackingpipeline.idTracking` di MySQL bertipe INT biasa
            // (bukan unsigned), jadi kolom referensi harus sama persis.
            $table->integer('idTracking');
            $table->string('support_type');
            $table->unsignedBigInteger('amount')->nullable();
            $table->string('item_name')->nullable();
            $table->string('service_form')->nullable();
            $table->text('notes')->nullable();
            $table->string('proof_path')->nullable();
            $table->string('proof_label')->nullable();
            $table->timestamp('proof_uploaded_at')->nullable();
            $table->unsignedBigInteger('confirmed_by')->nullable();
            $table->timestamp('createdAt')->useCurrent();
            $table->timestamp('updatedAt')->useCurrent();

            $table->unique('idTracking');
            $table->foreign('idTracking')->references('idTracking')->on('trackingpipeline')->onDelete('cascade');
            $table->foreign('confirmed_by')->references('id')->on('users')->onDelete('set null');
        });
    }

    public function down(): void
    {
        // Tabel domain tidak dihapus otomatis; lihat catatan migration domain.
    }
};
