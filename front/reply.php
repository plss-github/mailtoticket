<?php

use GlpiPlugin\Mailtoticket\Client;
use GlpiPlugin\Mailtoticket\Forward;
use GlpiPlugin\Mailtoticket\MailTicket;
use GlpiPlugin\Mailtoticket\Mailbox;
use GlpiPlugin\Mailtoticket\Rights;

/** Responde ao remetente de um e-mail da caixa, sem abrir chamado (POST; o CSRF é validado pelo GLPI). */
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
    'to'      => (string) ($_POST['rp_to'] ?? ''),
    'cc'      => (string) ($_POST['rp_cc'] ?? ''),
    'subject' => (string) ($_POST['rp_subject'] ?? ''),
    'note'    => (string) ($_POST['rp_note'] ?? ''),
    'note_html' => mb_substr((string) ($_POST['rp_note_html'] ?? ''), 0, 100000),
    'quote'   => !empty($_POST['rp_quote']),
];

$client = new Client($mailbox);
$sent   = null;
$error  = null;
$discard = !empty($_POST['rp_discard']) && Rights::canDiscard();
try {
    $message = $client->get($uid);
    $sent    = Forward::reply($mailbox, $client, $message, $input);

    // Opcional: respondido e resolvido, o e-mail pendente é descartado (não vira chamado)
    if ($discard) {
        MailTicket::discardMails($mailbox_id, [Client::messageKey($message)]);
    }
} catch (Throwable $e) {
    $error = $e->getMessage();
}
$client->restoreUnseen();

// Html::redirect() lança exceção no GLPI 11: fica fora do try/catch
if ($sent !== null) {
    Session::addMessageAfterRedirect(htmlescape(sprintf(
        __('Resposta enviada para %s.', 'mailtoticket'),
        implode(', ', array_merge($sent['to'], $sent['cc']))
    )));
    Html::redirect($discard ? $back : $self);
}
$input['note_html'] = \Glpi\RichText\RichText::getSafeHtml($input['note_html']);
$_SESSION['plugin_mailtoticket_rp_input'] = $input + ['open' => true]; // reabre o formulário com o que foi digitado
Session::addMessageAfterRedirect(htmlescape((string) $error), false, ERROR);
Html::redirect($self);
