<?php

namespace GlpiPlugin\Mailtoticket;

use CommonDBTM;
use Glpi\RichText\RichText;
use GLPIMailer;
use Laminas\Mail\Storage\Message;
use RuntimeException;
use Session;
use Symfony\Component\Mime\Address;
use UserEmail;

/**
 * Encaminha um e-mail da caixa para qualquer endereço (usa o envio de e-mail configurado no GLPI)
 * e guarda o histórico para a lista e a tela do e-mail.
 */
class Forward extends CommonDBTM
{
    public static $rightname = Rights::NAME;

    public const KIND_FORWARD    = 0;
    public const KIND_REPLY      = 1;
    public const MAX_RECIPIENTS  = 20;
    public const MAX_ATTACH_SIZE = 20 * 1048576; // soma dos anexos reenviados

    public static function getTable($classname = null)
    {
        return 'glpi_plugin_mailtoticket_forwards';
    }

    /**
     * Separa endereços (vírgula, ponto e vírgula, espaço ou quebra de linha) e valida cada um.
     *
     * @return array{valid:string[],invalid:string[]}
     */
    public static function parseAddresses(string $input): array
    {
        $valid = $invalid = [];
        foreach (preg_split('/[\s,;]+/', trim($input), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $a) {
            $a = trim($a, "<> \t");
            if (GLPIMailer::validateAddress($a)) {
                $valid[strtolower($a)] = $a;
            } else {
                $invalid[] = $a;
            }
        }
        return ['valid' => array_values($valid), 'invalid' => $invalid];
    }

    /** "Enc: assunto", sem repetir o prefixo. */
    public static function defaultSubject(string $subject): string
    {
        $subject = trim($subject);
        if (preg_match('/^(enc|fwd?)\s*:/i', $subject)) {
            return $subject;
        }
        return 'Enc: ' . ($subject !== '' ? $subject : __('(sem assunto)', 'mailtoticket'));
    }

    /**
     * @param array{to:string,cc?:string,subject?:string,note?:string,attachments?:bool} $in
     * @return array{to:string[],cc:string[]} destinatários a quem foi enviado
     */
    public static function send(Mailbox $mailbox, Client $client, string $uid, Message $message, array $in): array
    {
        global $CFG_GLPI;

        $to = self::parseAddresses((string) ($in['to'] ?? ''));
        $cc = self::parseAddresses((string) ($in['cc'] ?? ''));
        if ($to['invalid'] !== [] || $cc['invalid'] !== []) {
            throw new RuntimeException(sprintf(
                __('Endereço(s) de e-mail inválido(s): %s', 'mailtoticket'),
                implode(', ', array_merge($to['invalid'], $cc['invalid']))
            ));
        }
        if ($to['valid'] === []) {
            throw new RuntimeException(__('Informe pelo menos um destinatário.', 'mailtoticket'));
        }
        if (count($to['valid']) + count($cc['valid']) > self::MAX_RECIPIENTS) {
            throw new RuntimeException(sprintf(__('No máximo %d destinatários por encaminhamento.', 'mailtoticket'), self::MAX_RECIPIENTS));
        }

        $subject = trim((string) ($in['subject'] ?? '')) ?: self::defaultSubject(Client::subject($message));
        $subject = str_replace(["\r", "\n"], ' ', mb_substr($subject, 0, 250));
        $note    = trim((string) ($in['note'] ?? ''));

        // Conteúdo original (HTML já higienizado, como na tela do e-mail)
        $body      = $client->collectorShell()->getBody($message);
        $is_html   = (bool) preg_match('/<\s*(html|body|div|p|br|table|span|a|img)\b/i', $body);
        $body_html = $is_html ? RichText::getSafeHtml($body) : nl2br(htmlescape($body), false);
        $body_text = $is_html ? trim(html_entity_decode(strip_tags(preg_replace('/<\s*(br|\/p|\/div|\/tr|\/li)[^>]*>/i', "\n", $body)), ENT_QUOTES, 'UTF-8')) : $body;

        $info = [
            __('De:', 'mailtoticket')      => Client::from($message),
            __('Data:', 'mailtoticket')    => ($ts = Client::date($message)) ? date('d/m/Y H:i', $ts) : '',
            __('Assunto:', 'mailtoticket') => Client::subject($message),
            __('Para:', 'mailtoticket')    => Client::addresses($message, 'to'),
            'Cc:'                          => Client::addresses($message, 'cc'),
        ];
        $info = array_filter($info, static fn ($v) => trim((string) $v) !== '');

        $who  = trim(\User::getFriendlyNameById((int) Session::getLoginUserID()));
        $head = sprintf(__('Mensagem encaminhada por %s (caixa %s)', 'mailtoticket'), $who, $mailbox->fields['name']);

        $html = '';
        if ($note !== '') {
            $html .= '<p>' . nl2br(htmlescape($note), false) . '</p>';
        }
        $html .= '<hr><p style="color:#666"><b>' . htmlescape($head) . '</b></p><table style="color:#444;font-size:13px">';
        foreach ($info as $k => $v) {
            $html .= '<tr><td style="padding-right:8px;vertical-align:top"><b>' . htmlescape($k) . '</b></td><td>' . htmlescape((string) $v) . '</td></tr>';
        }
        $html .= '</table><br>' . $body_html;

        $text = ($note !== '' ? $note . "\n\n" : '') . "----------\n" . $head . "\n";
        foreach ($info as $k => $v) {
            $text .= $k . ' ' . $v . "\n";
        }
        $text .= "\n" . $body_text;

        // Remetente: o do GLPI (igual às notificações); respostas vão para quem encaminhou
        $from_addr = $CFG_GLPI['from_email'] ?: ($CFG_GLPI['admin_email'] ?? '');
        if (!GLPIMailer::validateAddress($from_addr)) {
            throw new RuntimeException(__('O GLPI não tem um e-mail de remetente configurado (Configurar > Notificações > Configuração de e-mail).', 'mailtoticket'));
        }
        $mailer = new GLPIMailer();
        $email  = $mailer->getEmail();
        $email->from(new Address($from_addr, $who !== '' ? sprintf(__('%s (via GLPI)', 'mailtoticket'), $who) : ($CFG_GLPI['from_email_name'] ?: '')));
        $email->to(...$to['valid']);
        if ($cc['valid'] !== []) {
            $email->cc(...$cc['valid']);
        }
        $reply = UserEmail::getDefaultForUser((int) Session::getLoginUserID());
        if ($reply !== '' && GLPIMailer::validateAddress($reply)) {
            $email->replyTo($reply);
        }
        $email->subject($subject)->html($html)->text($text);

        $attached = false;
        if (!empty($in['attachments'])) {
            $total = 0;
            foreach (Client::attachments($message) as $a) {
                $att = Client::attachmentContent($message, $a['idx']);
                if ($att === null) {
                    continue;
                }
                $total += strlen($att['data']);
                if ($total > self::MAX_ATTACH_SIZE) {
                    throw new RuntimeException(sprintf(__('Os anexos somam mais de %d MB. Desmarque "Incluir anexos" ou encaminhe sem eles.', 'mailtoticket'), self::MAX_ATTACH_SIZE / 1048576));
                }
                $email->attach($att['data'], $att['name'], $a['mime']);
                $attached = true;
            }
        }

        if (!$mailer->send()) {
            throw new RuntimeException(sprintf(__('Não foi possível enviar o e-mail: %s', 'mailtoticket'), $mailer->getError() ?: __('erro desconhecido', 'mailtoticket')));
        }

        (new self())->add([
            'plugin_mailtoticket_mailboxes_id' => (int) $mailbox->getID(),
            'message_key'                      => Client::messageKey($message),
            'recipients'                       => implode(', ', $to['valid']),
            'cc'                               => implode(', ', $cc['valid']),
            'subject'                          => $subject,
            'with_attachments'                 => $attached ? 1 : 0,
            'users_id'                         => (int) Session::getLoginUserID(),
        ]);

        return ['to' => $to['valid'], 'cc' => $cc['valid']];
    }

    /** "Re: assunto", sem repetir o prefixo. */
    public static function replySubject(string $subject): string
    {
        $subject = trim($subject);
        if (preg_match('/^(re|res)\s*:/i', $subject)) {
            return $subject;
        }
        return 'Re: ' . ($subject !== '' ? $subject : __('(sem assunto)', 'mailtoticket'));
    }

    /** Endereço para onde a resposta deve ir: Reply-To do e-mail, senão o remetente. */
    public static function replyAddress(Message $message): string
    {
        foreach (['reply-to', 'from'] as $h) {
            if (preg_match('/[^\s<>,;"\']+@[^\s<>,;"\']+/', Client::addresses($message, $h), $m) && GLPIMailer::validateAddress($m[0])) {
                return $m[0];
            }
        }
        return '';
    }

    /**
     * Responde ao remetente de um e-mail da caixa, sem abrir chamado. Sai pelo envio do GLPI com o nome da caixa;
     * as respostas do cliente voltam para o endereço da própria caixa (Reply-To).
     *
     * @param array{to:string,cc?:string,subject?:string,note:string,quote?:bool} $in
     * @return array{to:string[],cc:string[]}
     */
    public static function reply(Mailbox $mailbox, Client $client, Message $message, array $in): array
    {
        global $CFG_GLPI;

        $to = self::parseAddresses((string) ($in['to'] ?? ''));
        $cc = self::parseAddresses((string) ($in['cc'] ?? ''));
        if ($to['invalid'] !== [] || $cc['invalid'] !== []) {
            throw new RuntimeException(sprintf(
                __('Endereço(s) de e-mail inválido(s): %s', 'mailtoticket'),
                implode(', ', array_merge($to['invalid'], $cc['invalid']))
            ));
        }
        if ($to['valid'] === []) {
            throw new RuntimeException(__('Informe pelo menos um destinatário.', 'mailtoticket'));
        }
        if (count($to['valid']) + count($cc['valid']) > self::MAX_RECIPIENTS) {
            throw new RuntimeException(sprintf(__('No máximo %d destinatários por mensagem.', 'mailtoticket'), self::MAX_RECIPIENTS));
        }
        // Texto da resposta: HTML (editor) higienizado, com o texto simples como alternativa
        $note_html = trim((string) ($in['note_html'] ?? ''));
        if ($note_html !== '') {
            $safe = RichText::getSafeHtml($note_html);
            $note = trim(html_entity_decode(strip_tags((string) preg_replace('/<\s*(br|\/p|\/div|\/li)[^>]*>/i', "\n", $safe)), ENT_QUOTES, 'UTF-8'));
        } else {
            $safe = '';
            $note = trim((string) ($in['note'] ?? ''));
        }
        if ($note === '') {
            throw new RuntimeException(__('Escreva a mensagem da resposta.', 'mailtoticket'));
        }
        $subject = trim((string) ($in['subject'] ?? '')) ?: self::replySubject(Client::subject($message));
        $subject = str_replace(["\r", "\n"], ' ', mb_substr($subject, 0, 250));

        $html = '<div>' . ($safe !== '' ? $safe : nl2br(htmlescape($note), false)) . '</div>';
        $text = $note . "\n";
        if (!empty($in['quote'])) {
            $body      = $client->collectorShell()->getBody($message);
            $is_html   = (bool) preg_match('/<\s*(html|body|div|p|br|table|span|a|img)\b/i', $body);
            $body_html = $is_html ? RichText::getSafeHtml($body) : nl2br(htmlescape($body), false);
            $body_text = $is_html ? trim(html_entity_decode(strip_tags(preg_replace('/<\s*(br|\/p|\/div|\/tr|\/li)[^>]*>/i', "\n", $body)), ENT_QUOTES, 'UTF-8')) : $body;
            $ts        = Client::date($message);
            $intro     = $ts
                ? sprintf(__('Em %s, %s escreveu:', 'mailtoticket'), date('d/m/Y \à\s H:i', $ts), Client::from($message))
                : sprintf(__('%s escreveu:', 'mailtoticket'), Client::from($message));
            $html .= '<br><div style="color:#666">' . htmlescape($intro) . '</div>'
                . '<blockquote style="margin:.5em 0 0 .5em;padding-left:1em;border-left:2px solid #ccc;color:#555">' . $body_html . '</blockquote>';
            $text .= "\n" . $intro . "\n" . preg_replace('/^/m', '> ', $body_text) . "\n";
        }

        $from_addr = $CFG_GLPI['from_email'] ?: ($CFG_GLPI['admin_email'] ?? '');
        if (!GLPIMailer::validateAddress($from_addr)) {
            throw new RuntimeException(__('O GLPI não tem um e-mail de remetente configurado (Configurar > Notificações > Configuração de e-mail).', 'mailtoticket'));
        }
        $box_email = filter_var($mailbox->fields['login'], FILTER_VALIDATE_EMAIL) ? $mailbox->fields['login'] : '';

        $mailer = new GLPIMailer();
        $email  = $mailer->getEmail();
        $email->from(new Address($from_addr, (string) $mailbox->fields['name']));
        $email->to(...$to['valid']);
        if ($cc['valid'] !== []) {
            $email->cc(...$cc['valid']);
        }
        // O cliente responde para a caixa (vira um novo e-mail ali); sem endereço de caixa, para quem respondeu
        $reply = $box_email !== '' ? $box_email : UserEmail::getDefaultForUser((int) Session::getLoginUserID());
        if ($reply !== '' && GLPIMailer::validateAddress($reply)) {
            $email->replyTo($reply);
        }
        // Mantém a conversa encadeada no programa de e-mail do cliente
        try {
            $mid = trim(trim($message->getHeader('message-id')->getFieldValue()), '<>');
        } catch (\Throwable) {
            $mid = '';
        }
        if ($mid !== '' && !preg_match('/[\s<>]/', $mid)) {
            $email->getHeaders()->addIdHeader('In-Reply-To', $mid);
            $email->getHeaders()->addIdHeader('References', $mid);
        }
        $email->subject($subject)->html($html)->text($text);

        if (!$mailer->send()) {
            throw new RuntimeException(sprintf(__('Não foi possível enviar o e-mail: %s', 'mailtoticket'), $mailer->getError() ?: __('erro desconhecido', 'mailtoticket')));
        }

        (new self())->add([
            'plugin_mailtoticket_mailboxes_id' => (int) $mailbox->getID(),
            'message_key'                      => Client::messageKey($message),
            'recipients'                       => implode(', ', $to['valid']),
            'cc'                               => implode(', ', $cc['valid']),
            'subject'                          => $subject,
            'with_attachments'                 => 0,
            'users_id'                         => (int) Session::getLoginUserID(),
            'kind'                             => self::KIND_REPLY,
        ]);

        return ['to' => $to['valid'], 'cc' => $cc['valid']];
    }

    /** @return array<string,int> message_key => quantidade de envios do tipo (encaminhamento ou resposta) */
    public static function countByKeys(int $mailboxes_id, array $keys, int $kind = self::KIND_FORWARD): array
    {
        global $DB;

        if ($keys === []) {
            return [];
        }
        $out = [];
        foreach (
            $DB->request([
                'SELECT' => ['message_key', 'COUNT' => '* AS n'],
                'FROM'   => self::getTable(),
                'WHERE'  => ['plugin_mailtoticket_mailboxes_id' => $mailboxes_id, 'message_key' => $keys, 'kind' => $kind],
                'GROUPBY' => 'message_key',
            ]) as $row
        ) {
            $out[$row['message_key']] = (int) $row['n'];
        }
        return $out;
    }

    /** @return array<int,array{to:string,cc:string,by:string,date:string,attachments:bool,kind:int}> mais recente primeiro */
    public static function history(int $mailboxes_id, string $key): array
    {
        global $DB;

        $out = [];
        foreach (
            $DB->request([
                'FROM'  => self::getTable(),
                'WHERE' => ['plugin_mailtoticket_mailboxes_id' => $mailboxes_id, 'message_key' => $key],
                'ORDER' => 'id DESC',
            ]) as $r
        ) {
            $out[] = [
                'to'          => (string) $r['recipients'],
                'cc'          => (string) $r['cc'],
                'by'          => trim(\User::getFriendlyNameById((int) $r['users_id'])),
                'date'        => (string) $r['date_creation'],
                'attachments' => (bool) $r['with_attachments'],
                'kind'        => (int) $r['kind'],
            ];
        }
        return $out;
    }
}
