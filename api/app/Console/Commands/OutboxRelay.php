<?php

namespace App\Console\Commands;

use App\Domain\Outbox;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Relay da outbox: republica linhas pendentes (Redis estava fora) e apaga as antigas.
 * SIGTERM/SIGINT encerram depois da iteração atual.
 */
class OutboxRelay extends Command
{
    protected $signature = 'outbox:relay {--once : Publica o pendente uma vez e encerra}';

    protected $description = 'Publica no Redis as mensagens da outbox que ficaram pendentes';

    private bool $stopping = false;

    private bool $failing = false;

    public function handle(Outbox $outbox): int
    {
        $this->trap([SIGTERM, SIGINT], function () {
            $this->stopping = true;
        });

        $lastPrune = 0;
        do {
            try {
                $outbox->publishPending();
                if ($this->failing) {
                    Log::info('outbox:relay voltou a publicar.');
                    $this->failing = false;
                }
            } catch (Throwable $e) {
                // Registra só a queda, não cada tentativa.
                if (! $this->failing) {
                    Log::warning('outbox:relay sem publicar (Redis ou banco fora): '.$e::class);
                    $this->failing = true;
                }
                // Conexão possivelmente quebrada: a próxima iteração reconecta.
                app('redis')->purge('default');
            }

            if (time() - $lastPrune >= 600) {
                try {
                    $outbox->prune();
                } catch (Throwable) {
                    // Limpeza é opcional: tenta de novo na próxima janela.
                }
                $lastPrune = time();
            }

            if ($this->option('once')) {
                break;
            }
            sleep(1);
        } while (! $this->stopping);

        return self::SUCCESS;
    }
}
