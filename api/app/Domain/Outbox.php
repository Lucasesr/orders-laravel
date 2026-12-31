<?php

namespace App\Domain;

use App\Enums\OutboxType;
use Carbon\Carbon;
use Illuminate\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

/**
 * Outbox transacional. A mensagem da fila é gravada na mesma transação da mudança de estado,
 * então decisão e job valem juntos ou não valem. Depois do commit, a requisição publica no Redis.
 * Se o Redis estiver fora, a linha fica pendente e o comando outbox:relay publica depois.
 * Entrega é pelo menos uma vez: os jobs checam o estado antes de agir, então repetir não tem efeito extra.
 */
final class Outbox
{
    private const BATCH = 100;

    /** Precisa de transação aberta. A publicação só acontece depois do commit. */
    public function add(OutboxType $type, int $orderId, ?\DateTimeInterface $availableAt = null): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Outbox::add precisa de uma transação aberta.');
        }

        $now = now();
        $id = DB::table('outbox')->insertGetId([
            'type' => $type->value,
            'order_id' => $orderId,
            'available_at' => $availableAt ?? $now,
            'published_at' => null,
            'created_at' => $now,
        ]);

        // Falha aqui não pode virar erro da requisição: a linha continua pendente e o relay publica.
        DB::afterCommit(function () use ($id) {
            try {
                $this->publishOne($id);
            } catch (Throwable $e) {
                Log::warning('Outbox pendente, publicação imediata falhou: '.$e->getMessage());
            }
        });
    }

    /**
     * Publica uma linha. Trava a linha pela chave primária e pula se outro publicador já a pegou (SKIP LOCKED).
     * O atraso é o que resta de available_at, então um job agendado continua na hora certa mesmo se a publicação atrasar.
     */
    public function publishOne(int $id): bool
    {
        return DB::transaction(function () use ($id) {
            // Trava por chave primária (sem faixa de lacunas) e pula linha já travada por outro publicador.
            $row = DB::selectOne('SELECT type, order_id, available_at FROM outbox WHERE id = ? AND published_at IS NULL FOR UPDATE SKIP LOCKED', [$id]);
            if (! $row) {
                return false;
            }

            $job = OutboxType::from($row->type)->job((int) $row->order_id);
            // Atraso zero não vai com delay(): o Laravel mandaria o job ao conjunto de agendados em vez da fila.
            $remaining = Carbon::parse($row->available_at)->getTimestamp() - time();
            if ($remaining > 0) {
                $job->delay($remaining);
            }
            // Sem afterCommit na conexão: o push vai ao Redis agora, dentro desta transação curta.
            app(Dispatcher::class)->dispatchToQueue($job);

            DB::table('outbox')->where('id', $id)->update(['published_at' => now()]);

            return true;
        });
    }

    /** Publica até um lote de linhas pendentes mais velhas que a idade mínima. Para no primeiro erro (Redis fora). */
    public function publishPending(): int
    {
        $ids = DB::table('outbox')
            ->whereNull('published_at')
            ->where('created_at', '<=', now()->subSeconds((int) config('orders.outbox.min_age_seconds')))
            ->orderBy('id')
            ->limit(self::BATCH)
            ->pluck('id');

        $published = 0;
        foreach ($ids as $id) {
            if ($this->publishOne((int) $id)) {
                $published++;
            }
        }

        return $published;
    }

    /** Apaga linhas já publicadas há mais tempo que o prazo de retenção. */
    public function prune(): int
    {
        return DB::table('outbox')
            ->whereNotNull('published_at')
            ->where('published_at', '<', now()->subHours((int) config('orders.outbox.retention_hours')))
            ->delete();
    }
}
