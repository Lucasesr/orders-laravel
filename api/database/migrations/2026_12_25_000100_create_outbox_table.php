<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Outbox: mensagens para a fila gravadas na mesma transação da mudança de estado.
     * Quem publica no Redis é a própria requisição (depois do commit) ou o comando outbox:relay.
     */
    public function up(): void
    {
        Schema::create('outbox', function (Blueprint $table) {
            $table->id();
            // Nome curto e estável (process_order, ship_order), não nome de classe.
            $table->string('type', 30);
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->dateTime('available_at', 3);
            $table->dateTime('published_at', 3)->nullable();
            $table->dateTime('created_at', 3);
            // Busca de pendentes (published_at IS NULL, em ordem de id) e limpeza de publicadas.
            $table->index(['published_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outbox');
    }
};
