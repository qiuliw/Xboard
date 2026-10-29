<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_acceleration_apps', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->json('rules');
            $table->json('countries');
            $table->boolean('enabled')->default(false);
            $table->integer('sort')->default(0);
            $table->timestamps();
        });
        Schema::create('v2_acceleration_countries', function (Blueprint $table) {
            $table->string('code', 2)->primary();
            $table->string('name', 100);
            $table->json('proxy_names');
            $table->boolean('enabled')->default(false);
            $table->timestamps();
        });
        Schema::create('v2_dedicated_products', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('channel', 64);
            $table->string('country', 2);
            $table->string('transit_country', 2);
            $table->string('city_name', 100);
            $table->string('proxies_type', 16);
            $table->string('purpose_web', 100);
            $table->unsignedInteger('price'); // Retail price in cents; not the supplier's USD credit.
            $table->boolean('enabled')->default(false);
            $table->timestamps();
        });
        Schema::create('v2_dedicated_leases', function (Blueprint $table) {
            $table->id();
            $table->integer('order_id')->unique();
            $table->integer('user_id')->index();
            $table->unsignedBigInteger('product_id');
            $table->string('channel', 64);
            $table->string('status', 24)->default('pending');
            $table->json('product_snapshot');
            $table->string('upstream_id')->nullable();
            $table->string('upstream_order_id')->nullable();
            $table->unsignedBigInteger('expires_at')->nullable();
            $table->text('proxy')->nullable();
            $table->text('receipt')->nullable();
            $table->string('error', 160)->nullable();
            $table->timestamps();
            $table->unique(['channel', 'upstream_id']);
        });
        Schema::table('v2_order', function (Blueprint $table) {
            $table->integer('plan_id')->nullable()->change();
            if (!Schema::hasColumn('v2_order', 'product_kind')) {
                $table->string('product_kind', 20)->default('plan');
            }
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('v2_order')->where('product_kind', 'dedicated_ip')->exists()) {
            throw new \RuntimeException('独享 IP 已产生订单，禁止删除交付表；请先制定保留订单与资产的回滚方案。');
        }
        // Preserve additive order metadata: paid add-on orders must remain distinguishable.
        Schema::dropIfExists('v2_dedicated_leases');
        Schema::dropIfExists('v2_dedicated_products');
        Schema::dropIfExists('v2_acceleration_countries');
        Schema::dropIfExists('v2_acceleration_apps');
    }
};
