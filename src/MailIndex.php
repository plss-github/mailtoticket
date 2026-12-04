<?php

namespace GlpiPlugin\Mailtoticket;

use CommonDBTM;
use CronTask;
use Throwable;

/**
 * Índice (espelho descartável) dos cabeçalhos da caixa: assunto, remetente, data e prévia de cada e-mail.
 * A lista, os filtros e os contadores saem desta tabela em vez de ler a caixa pelo IMAP a cada tela.
 *
 * - Só entra o que é pequeno (resumo de ~0,5 KB por e-mail); o corpo e os anexos continuam no servidor.
 * - A sincronização é incremental: traz os e-mails novos (em lotes), apaga os que saíram do servidor
 *   e atualiza o "lido". O estado chamado/descartado continua vindo das tabelas do plugin.
 * - Pode ser apagado a qualquer momento: é refeito sozinho a partir do servidor.
 */
final class MailIndex extends CommonDBTM
{
    public static $rightname = Rights::NAME;

    /** Novos e-mails indexados por sincronização feita ao abrir a lista (o restante vem pela ação automática). */
    public const PAGE_BATCH = 300;
    /** Novos e-mails indexados por caixa a cada execução da ação automática. */
    public const CRON_BATCH = 1500;
    /** Segundos até a lista pedir nova sincronização ao servidor. */
    public const FRESH_FOR  = 60;
    private const PREVIEW_LEN = 200;

    public static function getTable($classname = null)
    {
        return 'glpi_plugin_mailtoticket_index';
    }

    // ---------------------------------------------------------------- sincronização

    private static function cache(): ?\Psr\SimpleCache\CacheInterface
    {
        global $GLPI_CACHE;

        return $GLPI_CACHE instanceof \Psr\SimpleCache\CacheInterface ? $GLPI_CACHE : null;
    }

    /** Força nova sincronização na próxima abertura da lista (botão Atualizar, caixa editada). */
    public static function invalidate(int $mailbox_id): void
    {
        try {
            self::cache()?->delete('mailtoticket_synced_' . $mailbox_id);
        } catch (Throwable) {
        }
    }

    /**
     * Sincroniza se faz mais de FRESH_FOR segundos que não sincroniza (ou se $force).
     *
     * @return array{total:int,indexed:int,added:int,removed:int,synced:bool}
     * @throws Throwable se não conseguir falar com o servidor
     */
    public static function syncIfStale(Mailbox $mailbox, Client $client, bool $force = false, int $limit = self::PAGE_BATCH): array
    {
        $id    = (int) $mailbox->getID();
        $stamp = 'mailtoticket_synced_' . $id;
        $c     = self::cache();
        try {
            if (!$force && $c?->get($stamp)) {
                return ['total' => self::count($id), 'indexed' => self::count($id), 'added' => 0, 'removed' => 0, 'synced' => false];
            }
        } catch (Throwable) {
        }
        $res = self::sync($mailbox, $client, $limit);
        // Só considera "em dia" quando já indexou tudo; senão a próxima abertura continua de onde parou
        try {
            if ($res['indexed'] >= $res['total']) {
                $c?->set($stamp, 1, self::FRESH_FOR);
            }
        } catch (Throwable) {
        }
        return $res + ['synced' => true];
    }

    /**
     * @return array{total:int,indexed:int,added:int,removed:int}
     * @throws Throwable
     */
    public static function sync(Mailbox $mailbox, Client $client, int $limit): array
    {
        global $DB;

        $id = (int) $mailbox->getID();
        $c  = self::cache();
        $lock = 'mailtoticket_synclock_' . $id;
        try {
            if ($c?->get($lock)) { // outra requisição está sincronizando esta caixa
                return ['total' => self::count($id), 'indexed' => self::count($id), 'added' => 0, 'removed' => 0];
            }
            $c?->set($lock, 1, 90);
        } catch (Throwable) {
        }

        try {
            $server = $client->serverIndex(); // seq => ['uid','seen']
            $by_uid = [];
            foreach ($server as $seq => $row) {
                $by_uid[$row['uid']] = ['seq' => $seq, 'seen' => $row['seen']];
            }

            $cached = [];
            foreach ($DB->request(['SELECT' => ['uid', 'seen'], 'FROM' => self::getTable(), 'WHERE' => ['plugin_mailtoticket_mailboxes_id' => $id]]) as $r) {
                $cached[(string) $r['uid']] = (int) $r['seen'];
            }

            // 1) saíram do servidor
            $gone = array_keys(array_diff_key($cached, $by_uid));
            foreach (array_chunk($gone, 500) as $part) {
                $DB->delete(self::getTable(), ['plugin_mailtoticket_mailboxes_id' => $id, 'uid' => $part]);
            }
            // 2) mudou o "lido"
            $to_seen = $to_unseen = [];
            foreach (array_intersect_key($cached, $by_uid) as $uid => $seen) {
                $now = $by_uid[$uid]['seen'] ? 1 : 0;
                if ($now !== $seen) {
                    $now ? $to_seen[] = (string) $uid : $to_unseen[] = (string) $uid;
                }
            }
            foreach ([[1, $to_seen], [0, $to_unseen]] as [$val, $list]) {
                foreach (array_chunk($list, 500) as $part) {
                    $DB->update(self::getTable(), ['seen' => $val], ['plugin_mailtoticket_mailboxes_id' => $id, 'uid' => $part]);
                }
            }
            // 3) novos (os mais recentes primeiro)
            $new_seqs = [];
            foreach ($by_uid as $uid => $row) {
                if (!isset($cached[$uid])) {
                    $new_seqs[] = $row['seq'];
                }
            }
            rsort($new_seqs);
            $new_seqs = array_slice($new_seqs, 0, max(0, $limit));
            $added = 0;
            foreach (array_chunk($new_seqs, 50) as $chunk) {
                foreach ($client->fetchBatch($chunk) as $it) {
                    if ($it['uid'] === '' || isset($cached[$it['uid']])) {
                        continue;
                    }
                    try {
                        $DB->insert(self::getTable(), self::toRow($id, $it));
                        $added++;
                    } catch (Throwable) {
                        // outra sincronização inseriu o mesmo e-mail: ignora
                    }
                }
            }
            $indexed = self::count($id);
            return ['total' => count($server), 'indexed' => $indexed, 'added' => $added, 'removed' => count($gone)];
        } finally {
            try {
                $c?->delete($lock);
            } catch (Throwable) {
            }
        }
    }

    private static function toRow(int $mailbox_id, array $it): array
    {
        return [
            'plugin_mailtoticket_mailboxes_id' => $mailbox_id,
            'uid'          => (string) $it['uid'],
            'uid_num'      => ctype_digit((string) $it['uid']) ? (int) $it['uid'] : 0,
            'message_key'  => (string) $it['key'],
            'subject'      => mb_substr((string) $it['subject'], 0, 255),
            'from_text'    => mb_substr((string) $it['from'], 0, 255),
            'date_mail'    => $it['date'],
            'seen'         => $it['unseen'] ? 0 : 1,
        ];
    }

    /** Ação automática: mantém o índice de todas as caixas ativas em dia (e termina a carga inicial das grandes). */
    public static function cronSyncIndex(CronTask $task): int
    {
        global $DB;

        $done = 0;
        foreach ($DB->request(['FROM' => Mailbox::getTable(), 'WHERE' => ['is_active' => 1]]) as $row) {
            $mailbox = new Mailbox();
            if (!$mailbox->getFromDB((int) $row['id'])) {
                continue;
            }
            try {
                $client = new Client($mailbox);
                $res    = self::sync($mailbox, $client, self::CRON_BATCH);
                $done  += $res['added'] + $res['removed'];
                Mailbox::recordCheck((int) $row['id'], null);
            } catch (Throwable $e) {
                Mailbox::recordCheck((int) $row['id'], $e->getMessage());
                $task->log(sprintf('%s: %s', $row['name'], $e->getMessage()));
            }
        }
        $task->addVolume($done);
        return $done > 0 ? 1 : 0;
    }

    public static function cronInfo($name): array
    {
        return ['description' => __('Atualização do índice de e-mails das caixas', 'mailtoticket')];
    }

    // ---------------------------------------------------------------- consultas

    public static function count(int $mailbox_id): int
    {
        global $DB;

        $r = $DB->request(['COUNT' => 'n', 'FROM' => self::getTable(), 'WHERE' => ['plugin_mailtoticket_mailboxes_id' => $mailbox_id]])->current();
        return (int) ($r['n'] ?? 0);
    }

    /** Remove do índice (sem tocar no servidor) os e-mails com estas chaves. */
    public static function forgetKeys(int $mailbox_id, array $keys): void
    {
        global $DB;

        foreach (array_chunk($keys, 500) as $part) {
            $DB->delete(self::getTable(), ['plugin_mailtoticket_mailboxes_id' => $mailbox_id, 'message_key' => $part]);
        }
    }

    /** @return string SQL das condições (sempre com $alias da tabela do índice 'i' e dos estados 't') */
    private static function where(int $mailbox_id, array $f, string $status): string
    {
        global $DB;

        $w = ['i.plugin_mailtoticket_mailboxes_id = ' . $mailbox_id];
        $q = trim((string) ($f['q'] ?? ''));
        if ($q !== '') {
            $like = $DB->quote('%' . addcslashes($q, '%_\\') . '%'); // collation _ci: ignora acento e maiúscula
            $w[]  = "(i.subject LIKE $like OR i.from_text LIKE $like)";
        }
        if (!empty($f['unseen'])) {
            $w[] = 'i.seen = 0';
        }
        if (!empty($f['since']) && ($t = strtotime($f['since'])) !== false) {
            $w[] = 'i.date_mail >= ' . (int) $t;
        }
        if (!empty($f['until']) && ($t = strtotime($f['until'])) !== false) {
            $w[] = 'i.date_mail < ' . ((int) $t + 86400);
        }
        $w[] = match ($status) {
            'pending'   => 't.id IS NULL',
            'linked'    => 't.id IS NOT NULL AND t.status <> ' . MailTicket::STATUS_DISCARDED,
            'discarded' => 't.status = ' . MailTicket::STATUS_DISCARDED,
            default     => '1 = 1',
        };
        return implode(' AND ', $w);
    }

    private static function from(): string
    {
        return '`' . self::getTable() . '` AS i LEFT JOIN `' . MailTicket::getTable() . '` AS t'
            . ' ON t.plugin_mailtoticket_mailboxes_id = i.plugin_mailtoticket_mailboxes_id AND t.message_key = i.message_key';
    }

    /**
     * Uma página da lista (mais recentes primeiro).
     *
     * @param array{q?:string,since?:string,until?:string,unseen?:bool} $f
     * @return array{items:array<int,array<string,mixed>>,total:int,next:?int}
     */
    public static function page(int $mailbox_id, array $f, string $status, int $start, int $per_page): array
    {
        global $DB;

        $per_page = max(1, $per_page);
        $start    = max(0, $start);
        $sql = 'SELECT i.uid, i.message_key, i.subject, i.from_text, i.date_mail, i.seen, i.preview, t.status AS t_status, t.tickets_id AS t_tickets_id FROM '
            . self::from() . ' WHERE ' . self::where($mailbox_id, $f, $status)
            . ' ORDER BY i.uid_num DESC, i.id DESC LIMIT ' . ($per_page + 1) . ' OFFSET ' . $start;
        $items = [];
        foreach ($DB->doQuery($sql) as $r) {
            $st               = $r['t_status'] === null ? null : (int) ($r['t_status'] ?: MailTicket::STATUS_TICKET);
            $linked           = $st !== null && $st !== MailTicket::STATUS_DISCARDED;
            $items[] = [
                'uid'        => (string) $r['uid'],
                'key'        => (string) $r['message_key'],
                'subject'    => (string) $r['subject'],
                'from'       => (string) $r['from_text'],
                'date'       => $r['date_mail'] !== null ? (int) $r['date_mail'] : null,
                'unseen'     => !(int) $r['seen'],
                'preview'    => $r['preview'] !== null ? (string) $r['preview'] : null,
                'followup'   => $st === MailTicket::STATUS_FOLLOWUP,
                'tickets_id' => $linked ? (int) $r['t_tickets_id'] : null,
                'discarded'  => $st === MailTicket::STATUS_DISCARDED,
            ];
        }
        $next = null;
        if (count($items) > $per_page) {
            array_pop($items);
            $next = $start + $per_page;
        }
        $tot = $DB->doQuery('SELECT COUNT(*) AS n FROM ' . self::from() . ' WHERE ' . self::where($mailbox_id, $f, $status))->fetch_assoc();
        return ['items' => $items, 'total' => (int) ($tot['n'] ?? 0), 'next' => $next];
    }

    /** @return array{pending:int,linked:int,discarded:int,all:int} */
    public static function counts(int $mailbox_id): array
    {
        global $DB;

        $r = $DB->doQuery(
            'SELECT COUNT(*) AS n_all, SUM(t.id IS NULL) AS n_pending, SUM(t.status = ' . MailTicket::STATUS_DISCARDED . ') AS n_disc FROM '
            . self::from() . ' WHERE i.plugin_mailtoticket_mailboxes_id = ' . $mailbox_id
        )->fetch_assoc();
        $all  = (int) ($r['n_all'] ?? 0);
        $pend = (int) ($r['n_pending'] ?? 0);
        $disc = (int) ($r['n_disc'] ?? 0);
        return ['pending' => $pend, 'linked' => max(0, $all - $pend - $disc), 'discarded' => $disc, 'all' => $all];
    }

    /** Guarda a prévia (primeiras palavras do corpo) para não buscá-la de novo no servidor. */
    public static function setPreview(int $mailbox_id, string $uid, string $text): void
    {
        global $DB;

        $DB->update(self::getTable(), ['preview' => mb_substr($text, 0, self::PREVIEW_LEN)], ['plugin_mailtoticket_mailboxes_id' => $mailbox_id, 'uid' => $uid]);
    }
}
