<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('public_id', 20)->unique();
            $table->string('name', 150);
            $table->string('city', 100);
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('public_id', 20)->unique();
            $table->string('sku', 30)->unique();
            $table->string('name', 150);
            $table->unsignedBigInteger('price_cents');
            $table->unsignedInteger('stock');
            $table->unsignedInteger('low_stock_threshold');
            $table->timestamps();
        });
        // Defesa em profundidade: o estoque nunca fica negativo, mesmo com um bug na aplicação.
        DB::statement('ALTER TABLE products ADD CONSTRAINT products_stock_nonnegative CHECK (stock >= 0)');

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('public_id', 20)->unique();
            $table->string('number', 20)->unique();
            $table->foreignId('customer_id')->constrained();
            $table->string('status', 20)->index();
            $table->unsignedBigInteger('total_cents');
            $table->string('created_by_name', 150);
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained();
            $table->string('sku', 30);
            $table->string('name', 150);
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('unit_price_cents');
        });

        Schema::create('order_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);
            $table->string('actor', 150)->nullable();
            $table->string('note', 500)->nullable();
            $table->dateTime('occurred_at', 3);
            $table->index(['order_id', 'id']);
        });

        // Uma linha por actionId: a unicidade no banco impede dupla decisão mesmo com corrida.
        Schema::create('order_decisions', function (Blueprint $table) {
            $table->id();
            $table->char('action_id', 36)->unique();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 10);
            $table->string('note', 500)->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('idempotency_key', 255);
            $table->char('request_hash', 64);
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'idempotency_key']);
        });

        // Contador de números de pedido, incrementado com trava de linha.
        Schema::create('counters', function (Blueprint $table) {
            $table->string('name', 50)->primary();
            $table->unsignedBigInteger('value');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('counters');
        Schema::dropIfExists('idempotency_keys');
        Schema::dropIfExists('order_decisions');
        Schema::dropIfExists('order_events');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('products');
        Schema::dropIfExists('customers');
    }
};
