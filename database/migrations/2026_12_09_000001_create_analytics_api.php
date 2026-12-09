<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AI analitik uchun faqat o'qiladigan API:
 *  - api_clients — xizmat akkauntlari (masalan AI_ANALITIK): token faqat xeshi saqlanadi, bekor qilinadi va yangilanadi;
 *  - api_request_logs — har bir murojaat jurnali;
 *  - staff.anon_code — xodimning o'zgarmas anonim identifikatori (X-001, X-002 …), API faqat shuni beradi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_clients', function (Blueprint $t) {
            $t->id();
            $t->string('name', 60)->unique();
            $t->string('token_hash', 64)->unique();
            $t->string('token_hint', 12);          // tokenning oxirgi belgilari — qaysi biri ekanini tanish uchun
            $t->string('scope', 30)->default('analytics:read');
            $t->text('allowed_ips')->nullable();   // vergul bilan; bo'sh — istalgan IP
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('api_request_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('api_client_id')->nullable()->constrained('api_clients')->nullOnDelete();
            $t->string('method', 8);
            $t->string('path', 160);
            $t->string('query', 500)->nullable();
            $t->unsignedSmallInteger('status');
            $t->unsignedInteger('rows')->nullable();
            $t->unsignedInteger('duration_ms')->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestamp('created_at')->useCurrent()->index();
        });

        Schema::table('staff', fn (Blueprint $t) => $t->string('anon_code', 12)->nullable()->unique());
        // mavjud xodimlarga — id tartibida, bir marta (keyin hech qachon o'zgarmaydi)
        $n = 0;
        foreach (DB::table('staff')->orderBy('id')->pluck('id') as $id) {
            DB::table('staff')->where('id', $id)->update(['anon_code' => sprintf('X-%03d', ++$n)]);
        }
    }

    public function down(): void
    {
        Schema::table('staff', fn (Blueprint $t) => $t->dropColumn('anon_code'));
        Schema::dropIfExists('api_request_logs');
        Schema::dropIfExists('api_clients');
    }
};
