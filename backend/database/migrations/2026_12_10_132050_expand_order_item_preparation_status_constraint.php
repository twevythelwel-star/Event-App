<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->unsignedSmallInteger('prep_minutes')->nullable();
        });

        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb', 'pgsql'], true)) {
            return;
        }

        $drop = DB::getDriverName() === 'pgsql' ? 'DROP CONSTRAINT' : 'DROP CHECK';
        DB::statement("ALTER TABLE order_items {$drop} order_items_prep_status_chk");
        DB::statement("ALTER TABLE order_items ADD CONSTRAINT order_items_prep_status_chk CHECK (preparation_status IN ('pending', 'accepted', 'preparing', 'ready', 'collected'))");
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb', 'pgsql'], true)) {
            $invalidRows = DB::table('order_items')->whereNotIn('preparation_status', ['pending', 'preparing', 'ready'])->count();
            if ($invalidRows > 0) {
                throw new RuntimeException('Cannot restore the older preparation status constraint while accepted or collected items exist.');
            }

            $drop = DB::getDriverName() === 'pgsql' ? 'DROP CONSTRAINT' : 'DROP CHECK';
            DB::statement("ALTER TABLE order_items {$drop} order_items_prep_status_chk");
            DB::statement("ALTER TABLE order_items ADD CONSTRAINT order_items_prep_status_chk CHECK (preparation_status IN ('pending', 'preparing', 'ready'))");
        }

        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn('prep_minutes');
        });
    }
};
