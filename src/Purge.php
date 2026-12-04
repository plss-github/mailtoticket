<?php

namespace GlpiPlugin\Mailtoticket;

use CronTask;
use Throwable;

/**
 * Exclusão definitiva: apaga o e-mail do SERVIDOR de e-mail e limpa os registros do plugin.
 * Só e-mails DESCARTADOS podem ser apagados (primeiro descarta, depois exclui); os que viraram
 * chamado/acompanhamento e os pendentes nunca são tocados.
 */
final class Purge
{
    /** Máximo de e-mails expurgados por caixa a cada execução da ação automática. */
    private const CRON_BATCH = 500;

    public static function cronInfo($name): array
    {
        return ['description' => __('Expurgo de e-mails descartados (apaga do servidor)', 'mailtoticket')];
    }

    /**
     * @param string[] $keys
     * @return array{removed:int,missing:int,skipped:int} apagados do servidor, já ausentes dele, ignorados (não estão descartados)
     * @throws \Throwable se não conseguir falar com o servidor (nada é alterado no GLPI)
     */
    public static function purgeKeys(Mailbox $mailbox, array $keys): array
    {
        global $DB;

        $mb_id = (int) $mailbox->getID();
        $keys  = array_values(array_unique(array_filter($keys, static fn ($k) => is_string($k) && preg_match('/^[0-9a-f]{40}$/', $k))));
        if ($keys === []) {
            return ['removed' => 0, 'missing' => 0, 'skipped' => 0];
        }

        // Só apaga e-mail já DESCARTADO (pendente, chamado e acompanhamento nunca são apagados)
        $states  = MailTicket::getStates($mb_id, $keys);
        $allowed = array_values(array_filter($keys, static fn ($k) => isset($states[$k]) && $states[$k]['status'] === MailTicket::STATUS_DISCARDED));
        $skipped = count($keys) - count($allowed);
        if ($allowed === []) {
            return ['removed' => 0, 'missing' => 0, 'skipped' => $skipped];
        }

        $client  = new Client($mailbox);
        $deleted = $client->deleteByKeys($allowed); // lança exceção se o servidor falhar

        // Servidor ok: limpa o que o plugin guardava sobre esses e-mails (inclusive os que já não estavam lá)
        $DB->delete(MailTicket::getTable(), [
            'plugin_mailtoticket_mailboxes_id' => $mb_id,
            'message_key'                      => $allowed,
            'status'                           => MailTicket::STATUS_DISCARDED,
        ]);
        $DB->delete(Forward::getTable(), ['plugin_mailtoticket_mailboxes_id' => $mb_id, 'message_key' => $allowed]);

        return ['removed' => count($deleted), 'missing' => count($allowed) - count($deleted), 'skipped' => $skipped];
    }

    /** Ação automática: expurga os descartados há mais de N dias (N vem da configuração da entidade da caixa). */
    public static function cronPurgeDiscarded(CronTask $task): int
    {
        global $DB;

        $total = 0;
        foreach ($DB->request(['FROM' => Mailbox::getTable(), 'WHERE' => ['is_active' => 1]]) as $row) {
            $mailbox = new Mailbox();
            if (!$mailbox->getFromDB((int) $row['id'])) {
                continue;
            }
            $days = (int) Configuration::getForEntity((int) $row['entities_id'])['purge_days'];
            if ($days <= 0) {
                continue; // expurgo desligado para esta caixa
            }
            $keys = [];
            foreach (
                $DB->request([
                    'SELECT' => ['message_key'],
                    'FROM'   => MailTicket::getTable(),
                    'WHERE'  => [
                        'plugin_mailtoticket_mailboxes_id' => (int) $row['id'],
                        'status'                           => MailTicket::STATUS_DISCARDED,
                        'date_creation'                    => ['<', date('Y-m-d H:i:s', time() - $days * DAY_TIMESTAMP)],
                    ],
                    'ORDER'  => 'date_creation ASC',
                    'LIMIT'  => self::CRON_BATCH,
                ]) as $k
            ) {
                $keys[] = $k['message_key'];
            }
            if ($keys === []) {
                continue;
            }
            try {
                $r = self::purgeKeys($mailbox, $keys);
                $total += $r['removed'] + $r['missing'];
                $task->addVolume($r['removed'] + $r['missing']);
                $task->log(sprintf(
                    __('Caixa "%s": %d apagado(s) do servidor, %d já ausente(s) (%d dia(s)).', 'mailtoticket'),
                    $mailbox->fields['name'],
                    $r['removed'],
                    $r['missing'],
                    $days
                ));
            } catch (Throwable $e) {
                $task->log(sprintf(__('Caixa "%s": falha ao expurgar: %s', 'mailtoticket'), $mailbox->fields['name'], $e->getMessage()));
            }
        }
        return $total > 0 ? 1 : 0;
    }
}
