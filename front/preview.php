<?php

use GlpiPlugin\Mailtoticket\Client;
use GlpiPlugin\Mailtoticket\MailIndex;
use GlpiPlugin\Mailtoticket\Mailbox;
use GlpiPlugin\Mailtoticket\Rights;

/** Prévia (primeiras palavras) do corpo dos e-mails visíveis na lista. Somente leitura (GET). */
Session::checkRight(Rights::NAME, READ);

$mailbox_id = (int) ($_GET['mailbox'] ?? 0);
$mailbox    = new Mailbox();
if ($mailbox_id <= 0 || !$mailbox->getFromDB($mailbox_id) || !$mailbox->fields['is_active'] || !Rights::canUseMailbox($mailbox)) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}
$uids = array_slice(array_filter((array) ($_GET['uid'] ?? []), 'is_string'), 0, 50);

$out    = [];
$client = new Client($mailbox);
foreach ($uids as $uid) {
    try {
        $message = $client->get($uid);
        $body    = $client->collectorShell()->getBody($message);
        if (preg_match('/<\s*(html|body|div|p|br|table|span|a|img)\b/i', $body)) {
            $body = preg_replace('/<(style|script|head)\b.*?<\/\1>/is', ' ', $body);
            $body = html_entity_decode(strip_tags(preg_replace('/<\s*(br|\/p|\/div|\/tr|\/li)[^>]*>/i', ' ', $body)), ENT_QUOTES, 'UTF-8');
        }
        $body = trim((string) preg_replace('/\s+/u', ' ', $body));
        $out[$uid] = mb_substr($body, 0, 160);
        MailIndex::setPreview($mailbox_id, $uid, $out[$uid]); // guarda: da próxima vez não busca no servidor
    } catch (Throwable) {
        $out[$uid] = '';
    }
}
$client->restoreUnseen();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, max-age=60');
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
exit;
