<?php

use GlpiPlugin\Mailtoticket\Mailbox;
use GlpiPlugin\Mailtoticket\Purge;
use GlpiPlugin\Mailtoticket\Rights;

/** Exclui e-mails definitivamente: APAGA do servidor de e-mail (POST; CSRF validado pelo GLPI). */
Session::checkRight(Rights::NAME, READ);
if (!Rights::canPurge()) {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}

$id      = (int) ($_POST['mailbox'] ?? 0);
$mailbox = new Mailbox();
if ($id <= 0 || !$mailbox->getFromDB($id) || !$mailbox->fields['is_active'] || !Rights::canUseMailbox($mailbox)) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

$keys = !empty($_POST['one']) ? [(string) $_POST['one']] : array_map('strval', (array) ($_POST['keys'] ?? []));

$msg = null;
$ok  = false;
try {
    $r = Purge::purgeKeys($mailbox, $keys);
    Toolbox::logInFile('mailtoticket', sprintf("purge mailbox=%d user=%d removed=%d missing=%d skipped=%d\n", $id, Session::getLoginUserID(), $r['removed'], $r['missing'], $r['skipped']));
    $ok  = true;
    $msg = sprintf(__('%d e-mail(s) excluído(s) definitivamente do servidor.', 'mailtoticket'), $r['removed'] + $r['missing'])
        . ($r['skipped'] > 0 ? ' ' . sprintf(__('%d ignorado(s): só e-mails descartados podem ser excluídos definitivamente.', 'mailtoticket'), $r['skipped']) : '');
} catch (Throwable $e) {
    Session::addMessageAfterRedirect(htmlescape(__('Não foi possível excluir: ', 'mailtoticket') . $e->getMessage()), false, ERROR);
}
if ($msg !== null) {
    Session::addMessageAfterRedirect(htmlescape($msg));
}

// Volta só para páginas do próprio plugin
$return = (string) ($_POST['return'] ?? '');
$prefix = PLUGIN_MAILTOTICKET_WEBDIR . '/front/';
// Apagado com sucesso: a página do próprio e-mail já não existe, então volta para a lista da caixa
if ($ok && str_starts_with($return, $prefix . 'message.php')) {
    $return = $prefix . 'messages.php?mailbox=' . $id;
}
Html::redirect(str_starts_with($return, $prefix) && !str_contains($return, "\n") ? $return : $prefix . 'messages.php?mailbox=' . $id);
