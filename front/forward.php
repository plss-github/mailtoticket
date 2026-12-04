<?php

use GlpiPlugin\Mailtoticket\Client;
use GlpiPlugin\Mailtoticket\Forward;
use GlpiPlugin\Mailtoticket\MailTicket;
use GlpiPlugin\Mailtoticket\Mailbox;
use GlpiPlugin\Mailtoticket\Rights;

/** Encaminha um e-mail da caixa a outros endereços (POST; o CSRF é validado pelo GLPI). */
Session::checkRight(Rights::NAME, READ);

if (!Rights::canForward()) {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}

$mailbox_id = (int) ($_POST['mailbox'] ?? 0);
$uid        = (string) ($_POST['uid'] ?? '');

$mailbox = new Mailbox();
if ($mailbox_id <= 0 || $uid === '' || !$mailbox->getFromDB($mailbox_id) || !$mailbox->fields['is_active'] || !Rights::canUseMailbox($mailbox)) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

$base = PLUGIN_MAILTOTICKET_WEBDIR . '/front';
$self = $base . '/message.php?mailbox=' . $mailbox_id . '&uid=' . rawurlencode($uid);
$back = $base . '/messages.php?mailbox=' . $mailbox_id;

$input = [
    'to'          => (string) ($_POST['fw_to'] ?? ''),
    'cc'          => (string) ($_POST['fw_cc'] ?? ''),
    'subject'     => (string) ($_POST['fw_subject'] ?? ''),
    'note'        => (string) ($_POST['fw_note'] ?? ''),
    'attachments' => !empty($_POST['fw_attachments']),
];

$client = new Client($mailbox);
$sent   = null;
$error  = null;
try {
    $message = $client->get($uid);
    $sent    = Forward::send($mailbox, $client, $uid, $message, $input);

    // Opcional: depois de encaminhar, o e-mail pendente é descartado (não vira chamado)
    if (!empty($_POST['fw_discard']) && Rights::canDiscard()) {
        MailTicket::discardMails($mailbox_id, [Client::messageKey($message)]);
    }
} catch (Throwable $e) {
    $error = $e->getMessage();
}
$client->restoreUnseen();

// Html::redirect() lança exceção no GLPI 11: fica fora do try/catch
if ($sent !== null) {
    $n = count($sent['to']) + count($sent['cc']);
    Session::addMessageAfterRedirect(htmlescape(sprintf(
        _n('E-mail encaminhado para %s.', 'E-mail encaminhado para %s (%d destinatários).', $n, 'mailtoticket'),
        implode(', ', array_merge($sent['to'], $sent['cc'])),
        $n
    )));
    Html::redirect(!empty($_POST['fw_discard']) && Rights::canDiscard() ? $back : $self);
}
$_SESSION['plugin_mailtoticket_fw_input'] = $input + ['open' => true]; // reabre o formulário com o que foi digitado
Session::addMessageAfterRedirect(htmlescape((string) $error), false, ERROR);
Html::redirect($self);
