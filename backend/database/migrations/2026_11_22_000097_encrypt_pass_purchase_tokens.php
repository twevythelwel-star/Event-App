<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Widen for the encrypted payload, then re-encrypt any plaintext tokens
        // written before the encrypted cast was introduced.
        Schema::table('pass_purchases', function (Blueprint $table) {
            $table->text('token')->change();
        });

        DB::table('pass_purchases')->orderBy('id')->chunk(200, function ($rows) {
            foreach ($rows as $row) {
                try {
                    Crypt::decryptString((string) $row->token);

                    continue; // already encrypted
                } catch (Throwable) {
                    // plaintext — encrypt below
                }

                DB::table('pass_purchases')->where('id', $row->id)
                    ->update(['token' => Crypt::encryptString((string) $row->token)]);
            }
        });
    }

    public function down(): void
    {
        // Decrypt back to plaintext before narrowing the column.
        DB::table('pass_purchases')->orderBy('id')->chunk(200, function ($rows) {
            foreach ($rows as $row) {
                try {
                    $plain = Crypt::decryptString((string) $row->token);
                    DB::table('pass_purchases')->where('id', $row->id)->update(['token' => $plain]);
                } catch (Throwable) {
                    // leave as-is
                }
            }
        });

        Schema::table('pass_purchases', function (Blueprint $table) {
            $table->string('token', 80)->change();
        });
    }
};
