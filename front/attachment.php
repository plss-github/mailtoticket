<?php

use GlpiPlugin\Mailtoticket\Client;
use GlpiPlugin\Mailtoticket\Mailbox;
use GlpiPlugin\Mailtoticket\Rights;

/**
 * Entrega um anexo de e-mail: exibido na tela (imagem, PDF, texto) ou, com ?download=1
 * (ou para tipos sem pré-visualização), como download. Só leitura: nada é gravado no GLPI.
 */
Session::checkRight(Rights::NAME, READ);

$mailbox_id = (int) ($_GET['mailbox'] ?? 0);
$uid        = (string) ($_GET['uid'] ?? '');
$idx        = (int) ($_GET['idx'] ?? -1);
$download   = !empty($_GET['download']);

$mailbox = new Mailbox();
if ($mailbox_id <= 0 || $uid === '' || $idx < 0 || !$mailbox->getFromDB($mailbox_id) || !$mailbox->fields['is_active'] || !Rights::canUseMailbox($mailbox)) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

$client = new Client($mailbox);
try {
    $att = Client::attachmentContent($client->get($uid), $idx);
} catch (Throwable) {
    $att = null;
}
$client->restoreUnseen();
if ($att === null) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

// Não confia no tipo declarado no e-mail: detecta pelo conteúdo
$data = $att['data'];
$real = (string) (new finfo(FILEINFO_MIME_TYPE))->buffer($data);
$kind = Client::previewKind($real);
// CSV é texto: o detector pode devolver text/csv ou text/plain, ambos tratados como texto
$inline = !$download && $kind !== null;

if ($inline && $kind === 'text') {
    if (!mb_check_encoding($data, 'UTF-8')) {
        $data = mb_convert_encoding($data, 'UTF-8', 'Windows-1252');
    }
    $type = 'text/plain; charset=utf-8';
} else {
    $type = $inline ? $real : 'application/octet-stream';
}

$ascii = preg_replace('/[^A-Za-z0-9._-]+/', '_', $att['name']) ?: 'anexo';
while (ob_get_level() > 0) {
    ob_end_clean();
}
header('Content-Type: ' . $type);
header('Content-Length: ' . strlen($data));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($att['name']));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=300');
if ($kind !== 'pdf') {
    // imagem/texto: sem script nem recursos externos mesmo que o conteúdo seja malicioso
    header("Content-Security-Policy: sandbox; default-src 'none'; style-src 'unsafe-inline'; img-src data:");
}
echo $data;
exit;
