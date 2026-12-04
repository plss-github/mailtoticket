<?php

namespace GlpiPlugin\Mailtoticket;

use GLPIKey;
use Laminas\Mail\Header\AbstractAddressList;
use Laminas\Mail\Protocol\Imap as ImapProtocol;
use Laminas\Mail\Storage;
use Laminas\Mail\Storage\Imap as ImapStorage;
use Laminas\Mail\Storage\AbstractStorage;
use Laminas\Mail\Storage\Message;
use MailCollector;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;
use Toolbox;

/**
 * Leitura (somente leitura) de uma caixa de e-mail usando as mesmas
 * bibliotecas do coletor nativo. Não marca como lido, não move e não apaga.
 */
final class Client
{
    private ?AbstractStorage $storage = null;
    /** @var int[] */
    private array $unseen_to_restore = [];

    public function __construct(private readonly Mailbox $mailbox)
    {
    }

    /** Pede nova sincronização do índice desta caixa na próxima abertura da lista. */
    public static function bustCache(int $mailbox_id): void
    {
        MailIndex::invalidate($mailbox_id);
    }

    public function storage(): AbstractStorage
    {
        if ($this->storage !== null) {
            return $this->storage;
        }

        $f      = $this->mailbox->fields;
        $config = Toolbox::parseMailServerConnectString($f['host']);

        $params = [
            'host'     => $config['address'],
            'user'     => $f['login'],
            'password' => (new GLPIKey())->decrypt($f['passwd'] ?? ''),
            'port'     => $config['port'],
        ];
        if (!empty($config['ssl'])) {
            $params['ssl'] = 'SSL';
        }
        if (!empty($config['tls'])) {
            $params['ssl'] = 'TLS';
        }
        if (!empty($config['mailbox'])) {
            $params['folder'] = mb_convert_encoding($config['mailbox'], 'UTF7-IMAP', 'UTF-8');
        }
        if (($config['validate-cert'] ?? true) === false) {
            $params['novalidatecert'] = true;
        }

        $storage = Toolbox::getMailServerStorageInstance($config['type'], $params);
        if ($storage === null) {
            throw new RuntimeException(sprintf(__('Tipo de servidor não suportado: %s', 'mailtoticket'), $config['type']));
        }

        return $this->storage = $storage;
    }

    /**
     * Testa a conexão com os dados salvos.
     *
     * @return array{ok:bool,message:string}
     */
    public static function test(Mailbox $mailbox): array
    {
        $warnings = [];
        set_error_handler(static function (int $no, string $str) use (&$warnings): bool {
            $warnings[] = $str;
            return true;
        });
        try {
            $client  = new self($mailbox);
            $storage = $client->storage();
            $total   = $storage->countMessages();
            Mailbox::recordCheck((int) $mailbox->getID(), null);
            return ['ok' => true, 'message' => sprintf(
                __('Conexão estabelecida com sucesso. %d e-mail(s) na pasta.', 'mailtoticket'),
                $total
            )];
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            if ($warnings !== []) {
                $msg .= ' (' . implode('; ', array_unique($warnings)) . ')';
            }
            if (str_contains((string) $mailbox->fields['host'], 'imap-oauth')) {
                $msg .= ' — ' . __('Verifique se a conta ainda está autorizada em Configurar > OAuth IMAP e se o plugin está ativo.', 'mailtoticket');
            }
            Mailbox::recordCheck((int) $mailbox->getID(), $msg);
            return ['ok' => false, 'message' => __('Falha na conexão: ', 'mailtoticket') . $msg];
        } finally {
            restore_error_handler();
        }
    }

    /** E-mail do remetente (From), em minúsculas. */
    public static function senderEmail(Message $msg): ?string
    {
        try {
            $h = $msg->getHeader('from');
            if ($h instanceof AbstractAddressList) {
                foreach ($h->getAddressList() as $a) {
                    if ($a->getEmail()) {
                        return mb_strtolower($a->getEmail());
                    }
                }
            }
        } catch (Throwable) {
        }
        return null;
    }

    private function imapProtocol(): ?ImapProtocol
    {
        $storage = $this->storage();
        if (!$storage instanceof ImapStorage) {
            return null;
        }
        return (fn () => $this->protocol)->call($storage);
    }

    /**
     * Lista leve (seq => uid e lido) de TODA a caixa: poucas consultas IMAP, sem baixar cabeçalhos.
     *
     * @return array<int,array{uid:string,seen:bool}>
     */
    public function serverIndex(): array
    {
        $storage = $this->storage();
        $total   = $storage->countMessages();
        $out     = [];
        if ($total === 0) {
            return $out;
        }
        $proto = $this->imapProtocol();
        if ($proto !== null) {
            for ($from = 1; $from <= $total; $from += 5000) {
                $to   = min($total, $from + 4999);
                $data = $proto->fetch(['UID', 'FLAGS'], $from, $to);
                if ($from === $to && isset($data['UID'])) { // com 1 só mensagem a resposta vem sem a chave do número
                    $data = [$from => $data];
                }
                foreach ($data as $n => $d) {
                    if (is_array($d) && isset($d['UID'])) {
                        $out[(int) $n] = ['uid' => (string) $d['UID'], 'seen' => in_array('\\Seen', (array) ($d['FLAGS'] ?? []), true)];
                    }
                }
            }
            return $out;
        }
        foreach ($storage->getUniqueId() as $n => $uid) { // POP3: não há "lido" no servidor
            $out[(int) $n] = ['uid' => (string) $uid, 'seen' => false];
        }
        return $out;
    }

    /**
     * Cabeçalhos de vários e-mails de uma vez (1 requisição IMAP por lote).
     *
     * @param int[] $seqs
     * @return array<int,array<string,mixed>> seq => item
     */
    public function fetchBatch(array $seqs): array
    {
        $out   = [];
        $proto = $this->imapProtocol();

        if ($proto !== null) {
            $data = $proto->fetch(['UID', 'FLAGS', 'RFC822.HEADER'], $seqs);
            foreach ($seqs as $n) {
                $d = $data[$n] ?? null;
                if (!is_array($d) || !isset($d['RFC822.HEADER'])) {
                    continue;
                }
                try {
                    $msg = new Message(['headers' => $d['RFC822.HEADER']]);
                    $out[$n] = $this->summarize($msg, (string) ($d['UID'] ?? ''), !in_array('\\Seen', (array) ($d['FLAGS'] ?? []), true));
                } catch (Throwable) {
                    continue;
                }
            }
            return $out;
        }

        $storage = $this->storage();
        foreach ($seqs as $n) {
            try {
                $msg = $storage->getMessage($n);
                $out[$n] = $this->summarize($msg, (string) $storage->getUniqueId($n), !$msg->hasFlag(Storage::FLAG_SEEN));
            } catch (Throwable) {
                continue;
            }
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private function summarize(Message $msg, string $uid, bool $unseen): array
    {
        return [
            'uid'     => $uid,
            'key'     => self::messageKey($msg),
            'subject' => self::subject($msg),
            'from'    => self::from($msg),
            'date'    => self::date($msg),
            'unseen'  => $unseen,
        ];
    }

    /** Desfaz o "lido" causado pela leitura dos e-mails abertos nesta requisição. */
    public function restoreUnseen(): void
    {
        $proto = $this->imapProtocol();
        foreach ($this->unseen_to_restore as $num) {
            try {
                $proto?->store(['\\Seen'], $num, null, '-', true);
            } catch (Throwable) {
                // melhor esforço
            }
        }
        $this->unseen_to_restore = [];
    }

    public function get(string $uid): Message
    {
        $storage = $this->storage();
        $num     = $storage->getNumberByUniqueId($uid);
        $msg     = $storage->getMessage($num);

        // Ler o corpo (RFC822.TEXT) marca o e-mail como lido no servidor. Para manter a caixa
        // intacta (ex.: coletor nativo "só não lidos"), restoreUnseen() devolve o estado.
        if ($this->imapProtocol() !== null && !$msg->hasFlag(Storage::FLAG_SEEN)) {
            $this->unseen_to_restore[] = $num;
        }

        // O core do GLPI quebra ao montar o chamado se o e-mail não tem o cabeçalho Date
        if (!$msg->getHeaders()->has('date')) {
            $msg->getHeaders()->addHeaderLine('Date', date(DATE_RFC2822));
        }

        return $msg;
    }

    /**
     * "Coletor" em memória (sem gravar nada) que reaproveita o parser do core:
     * getBody(), getAttached(), buildTicket()...
     */
    public function collectorShell(): MailCollector
    {
        $f  = $this->mailbox->fields;
        $mc = new MailCollector();
        $mc->fields = [
            'id'                     => 0,
            'name'                   => $f['login'] ?? '',
            'host'                   => $f['host'],
            'login'                  => $f['login'],
            'filesize_max'           => (int) $f['filesize_max'],
            'is_active'              => 1,
            'use_mail_date'          => 0,
            'requester_field'        => 0,
            'add_to_to_observer'     => (int) $f['add_to_to_observer'],
            'add_cc_to_observer'     => (int) $f['add_cc_to_observer'],
            'collect_only_unread'    => 0,
            'create_user_from_email' => 0, // regra: nunca criar usuário a partir do e-mail
            'errors'                 => 0,
        ];
        return $mc;
    }

    public static function messageKey(Message $msg): string
    {
        try {
            $id = trim($msg->getHeader('message-id')->getFieldValue());
        } catch (Throwable) {
            $id = '';
        }
        if ($id === '') {
            $id = 'MISSING_' . $msg->getHeaders()->toString();
        }
        return sha1($id);
    }

    /** sha1 do assunto sem prefixos de resposta/encaminhamento (Re:, RES:, Fwd:, ...), para achar a mesma conversa. */
    public static function subjectKey(string $subject): ?string
    {
        $s = mb_strtolower(trim($subject));
        do {
            $before = $s;
            $s = preg_replace('/^\s*(re|res|rv|fw|fwd|enc|tr|aw|antw)\s*(\[\d+\])?\s*:\s*/u', '', $s) ?? $s;
        } while ($s !== $before);
        $s = trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
        return mb_strlen($s) >= 4 ? sha1($s) : null; // assuntos curtos demais dariam falso positivo
    }

    /**
     * Chaves (mesmo formato de messageKey) dos e-mails citados em In-Reply-To/References.
     *
     * @return string[]
     */
    public static function referencedKeys(Message $msg): array
    {
        $keys = [];
        foreach (['in-reply-to', 'references'] as $h) {
            try {
                $value = $msg->getHeader($h)->getFieldValue();
            } catch (Throwable) {
                continue;
            }
            if (preg_match_all('/<[^<>\s]+>/', (string) $value, $m)) {
                foreach ($m[0] as $id) {
                    $keys[] = sha1($id);
                }
            }
        }
        return array_values(array_unique($keys));
    }

    public static function subject(Message $msg): string
    {
        try {
            return trim($msg->getHeader('subject')->getFieldValue());
        } catch (Throwable) {
            return '';
        }
    }

    /** @return string "Nome <email>" */
    /**
     * "Nome <email>" -> nome, e-mail, iniciais e cor (matiz estável por remetente) para o avatar.
     *
     * @return array{name:string,email:string,initials:string,hue:int}
     */
    public static function sender(string $from): array
    {
        $email = '';
        if (preg_match('/<([^<>]+)>/', $from, $m)) {
            $email = trim($m[1]);
            $name  = trim(trim(substr($from, 0, strpos($from, '<'))), " \t\"'");
        } else {
            $name = trim($from);
            if (str_contains($name, '@')) {
                $email = $name;
                $name  = '';
            }
        }
        $label = $name !== '' ? $name : $email;
        $words = preg_split('/[\s._@-]+/u', $label, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $ini   = '';
        foreach (array_slice($words, 0, 2) as $w) {
            $ini .= mb_strtoupper(mb_substr($w, 0, 1));
        }
        return [
            'name'     => $name !== '' ? $name : $email,
            'email'    => $email,
            'initials' => $ini !== '' ? $ini : '?',
            'hue'      => crc32(mb_strtolower($email !== '' ? $email : $label)) % 360,
        ];
    }

    public static function from(Message $msg): string
    {
        return self::addresses($msg, 'from');
    }

    public static function addresses(Message $msg, string $header): string
    {
        try {
            $h = $msg->getHeader($header);
            if (!$h instanceof AbstractAddressList) {
                return '';
            }
            $out = [];
            foreach ($h->getAddressList() as $a) {
                $name  = trim((string) $a->getName());
                $email = (string) $a->getEmail();
                $out[] = $name !== '' ? "$name <$email>" : $email;
            }
            return implode(', ', $out);
        } catch (Throwable) {
            return '';
        }
    }

    public static function date(Message $msg): ?int
    {
        try {
            $ts = strtotime($msg->getHeader('date', 'string'));
            return $ts === false ? null : $ts;
        } catch (Throwable) {
            return null;
        }
    }

    /** Extensões -> tipo, para quando o e-mail declara application/octet-stream. */
    private const EXT_MIME = [
        'pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'gif' => 'image/gif', 'webp' => 'image/webp', 'bmp' => 'image/bmp', 'txt' => 'text/plain', 'csv' => 'text/plain',
        'log' => 'text/plain',
    ];

    /** Tipos exibidos na tela (nunca HTML/SVG: poderiam executar script). */
    private const PREVIEW_MIME = [
        'image/png' => 'image', 'image/jpeg' => 'image', 'image/gif' => 'image', 'image/webp' => 'image', 'image/bmp' => 'image',
        'application/pdf' => 'pdf', 'text/plain' => 'text', 'text/csv' => 'text',
    ];

    /** 'image' | 'pdf' | 'text' | null (sem pré-visualização) */
    public static function previewKind(string $mime): ?string
    {
        return self::PREVIEW_MIME[strtolower(trim($mime))] ?? null;
    }

    /**
     * Partes de anexo (com nome de arquivo), na ordem em que aparecem; idx é a posição nesta lista.
     *
     * @return array<int,array{idx:int,name:string,mime:string,kind:?string,size:int,part:object}>
     */
    private static function attachmentParts(Message $msg): array
    {
        $out = [];
        try {
            if (!$msg->isMultipart()) {
                return [];
            }
            foreach (new RecursiveIteratorIterator($msg) as $part) {
                try {
                    $disp = $part->getHeader('content-disposition');
                    $name = method_exists($disp, 'getParameter') ? $disp->getParameter('filename') : null;
                } catch (Throwable) {
                    continue; // parte sem content-disposition
                }
                if (!$name) {
                    continue;
                }
                $name = (string) $name;
                if (str_starts_with($name, '=?')) {
                    $name = mb_decode_mimeheader($name);
                }
                $mime = '';
                try {
                    $mime = strtolower((string) $part->getHeader('content-type')->getType());
                } catch (Throwable) {
                }
                $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                if (($mime === '' || $mime === 'application/octet-stream') && isset(self::EXT_MIME[$ext])) {
                    $mime = self::EXT_MIME[$ext];
                }
                $enc = '';
                try {
                    $enc = strtolower(trim((string) $part->getHeader('content-transfer-encoding')->getFieldValue()));
                } catch (Throwable) {
                }
                $raw  = 0;
                try {
                    $raw = strlen((string) $part->getContent());
                } catch (Throwable) {
                }
                $out[] = [
                    'idx'  => count($out),
                    'name' => $name,
                    'mime' => $mime ?: 'application/octet-stream',
                    'kind' => self::previewKind($mime),
                    'size' => $enc === 'base64' ? (int) ($raw * 3 / 4) : $raw,
                    'part' => $part,
                ];
            }
        } catch (Throwable) {
        }
        return $out;
    }

    /** @return array<int,array{idx:int,name:string,mime:string,kind:?string,size:int}> */
    public static function attachments(Message $msg): array
    {
        return array_map(static function (array $a): array {
            unset($a['part']);
            return $a;
        }, self::attachmentParts($msg));
    }

    /**
     * Conteúdo (decodificado) de um anexo.
     *
     * @return array{name:string,mime:string,data:string}|null
     */
    public static function attachmentContent(Message $msg, int $idx): ?array
    {
        $a = self::attachmentParts($msg)[$idx] ?? null;
        if ($a === null) {
            return null;
        }
        $part = $a['part'];
        $data = (string) $part->getContent();
        $enc  = '';
        try {
            $enc = strtolower(trim((string) $part->getHeader('content-transfer-encoding')->getFieldValue()));
        } catch (Throwable) {
        }
        $data = match ($enc) {
            'base64'           => (string) base64_decode($data),
            'quoted-printable' => quoted_printable_decode($data),
            default            => $data,
        };
        return ['name' => $a['name'], 'mime' => $a['mime'], 'data' => $data];
    }

    /**
     * APAGA e-mails do servidor (irreversível). Localiza pela chave (sha1 do Message-ID), confere de novo
     * a chave logo antes de marcar cada um como excluído (a numeração muda se a caixa for alterada
     * por outro cliente) e, em IMAP, expurga no fim.
     *
     * @param string[] $keys
     * @return string[] chaves que existiam no servidor e foram apagadas (as demais já não estavam lá)
     */
    public function deleteByKeys(array $keys): array
    {
        $want = array_flip($keys);
        if ($want === []) {
            return [];
        }
        $storage = $this->storage();
        $total   = $storage->countMessages();

        // 1) Localiza (do mais novo para o mais antigo, em lotes de cabeçalhos)
        $found = []; // seq => key
        for ($hi = $total; $hi >= 1; $hi -= 200) {
            $seqs = range($hi, max(1, $hi - 199));
            foreach ($this->fetchBatch($seqs) as $n => $it) {
                if (isset($want[$it['key']])) {
                    $found[$n] = $it['key'];
                }
            }
        }
        if ($found === []) {
            return [];
        }
        krsort($found); // do maior número para o menor

        // 2) Marca como excluído (confirmando a chave) e expurga
        $proto   = $this->imapProtocol();
        $deleted = [];
        foreach ($found as $n => $key) {
            $now = $this->fetchBatch([$n])[$n]['key'] ?? null;
            if ($now !== $key) {
                continue; // a caixa mudou desde a busca: não arrisca apagar outro e-mail
            }
            if ($proto !== null) {
                if (!$proto->store(['\\Deleted'], $n, null, '+')) {
                    throw new RuntimeException(__('O servidor recusou marcar o e-mail como excluído.', 'mailtoticket'));
                }
            } else {
                $storage->removeMessage($n); // POP3: efetivado ao fechar a conexão
            }
            $deleted[$key] = true;
        }
        if ($proto !== null && $deleted !== []) {
            if (!$proto->expunge()) {
                throw new RuntimeException(__('E-mails marcados como excluídos, mas o servidor não confirmou o expurgo.', 'mailtoticket'));
            }
        }
        MailIndex::forgetKeys((int) $this->mailbox->getID(), array_keys($deleted));
        self::bustCache((int) $this->mailbox->getID());

        return array_keys($deleted);
    }

    /** @return string[] nomes dos anexos */
    public static function attachmentNames(Message $msg): array
    {
        $names = [];
        try {
            if (!$msg->isMultipart()) {
                return [];
            }
            foreach (new RecursiveIteratorIterator($msg) as $part) {
                try {
                    $disp = $part->getHeader('content-disposition');
                    $name = method_exists($disp, 'getParameter') ? $disp->getParameter('filename') : null;
                    if ($name) {
                        $names[] = (string) $name;
                    }
                } catch (Throwable) {
                    // parte sem content-disposition
                }
            }
        } catch (Throwable) {
        }
        return $names;
    }
}
