<?php

namespace GlpiPlugin\Mailtoticket;

use Glpi\RichText\RichText;
use Html;
use ITILCategory;
use Laminas\Mail\Storage\Message;
use Ticket;
use User;

/**
 * Dados da tela de um e-mail (usados na página inteira e no painel de leitura).
 */
final class MessageView
{
    /** @return array<string,mixed> contexto para templates/message.html.twig */
    public static function context(Mailbox $mailbox, Client $client, string $uid, Message $message): array
    {
        global $DB;

        $mailbox_id = (int) $mailbox->getID();
        $base       = PLUGIN_MAILTOTICKET_WEBDIR . '/front';
        $self       = $base . '/message.php?mailbox=' . $mailbox_id . '&uid=' . rawurlencode($uid);
        $back       = $base . '/messages.php?mailbox=' . $mailbox_id;

        $body        = $client->collectorShell()->getBody($message);
        $att_base    = $base . '/attachment.php?mailbox=' . $mailbox_id . '&uid=' . rawurlencode($uid) . '&idx=';
        $attachments = array_map(
            static fn (array $a): array => $a + ['url' => $att_base . $a['idx']],
            Client::attachments($message)
        );
        $client->restoreUnseen();
        $is_html   = (bool) preg_match('/<\s*(html|body|div|p|br|table|span|a|img)\b/i', $body);
        $body_html = $is_html ? RichText::getSafeHtml($body) : nl2br(htmlescape($body), false);

        $key    = Client::messageKey($message);
        $state  = MailTicket::getState($mailbox_id, $key);
        $linked = ($state !== null && $state['status'] !== MailTicket::STATUS_DISCARDED) ? $state : null;

        // Remetente: é usuário do GLPI? (apenas consulta; o plugin nunca cria usuário)
        $sender_email = Client::senderEmail($message);
        $sender_user  = null;
        if ($sender_email !== null) {
            $u = $DB->request([
                'SELECT'    => ['glpi_useremails.users_id AS id'],
                'FROM'      => 'glpi_useremails',
                'LEFT JOIN' => ['glpi_users' => ['FKEY' => ['glpi_useremails' => 'users_id', 'glpi_users' => 'id']]],
                'WHERE'     => ['glpi_useremails.email' => $sender_email],
                'ORDER'     => ['glpi_users.is_active DESC', 'glpi_users.is_deleted ASC'],
                'LIMIT'     => 1,
            ])->current();
            if ($u) {
                $usr = new User();
                if ($usr->getFromDB((int) $u['id'])) {
                    $sender_user = [
                        'id'     => (int) $usr->getID(),
                        'name'   => trim($usr->fields['firstname'] . ' ' . $usr->fields['realname']) ?: $usr->fields['name'],
                        'login'  => $usr->fields['name'],
                        'active' => (bool) $usr->fields['is_active'],
                        'url'    => User::getFormURLWithID($usr->getID()),
                    ];
                }
            }
        }

        // Chamado ao qual este e-mail responde (se houver)
        $related = null;
        if ($linked === null && $state === null) {
            $found = TicketCreator::relatedTicket($mailbox, $client, $message);
            if ($found !== null) {
                $t       = $found['ticket'];
                $related = [
                    'via'    => $found['via'],
                    'id'     => (int) $t->getID(),
                    'name'   => $t->fields['name'],
                    'status' => Ticket::getStatus((int) $t->fields['status']),
                    'closed' => (int) $t->fields['status'] === Ticket::CLOSED,
                    'url'    => Ticket::getFormURLWithID($t->getID()),
                    'can_followup' => $t->canAddFollowups(),
                    'sender_role'  => TicketCreator::senderRole($t, (int) ($sender_user['id'] ?? 0), $sender_email),
                    'can_observer' => $t->canUpdateItem(),
                ];
            }
        }

        $category_html  = '';
        $requester_html = '';
        $js             = '';
        if ($state === null) {
            $entity      = (int) $mailbox->fields['entities_id'];
            $rand        = mt_rand();
            $default_cat = $mailbox->getTicketDefaults()['itilcategories_id'];
            $category_html = ITILCategory::dropdown([
                'name'        => 'itilcategories_id',
                'value'       => $default_cat,
                'rand'        => $rand,
                'display'     => false,
                'entity'      => $entity,
                'entity_sons' => true,
                'width'       => '100%',
            ]);
            // Remetente sem usuário: ao desmarcar "Usar como requerente", permite escolher um usuário do GLPI
            $urand = 0;
            if ($sender_user === null) {
                $urand          = mt_rand();
                $requester_html = User::dropdown([
                    'name'        => 'requester_users_id',
                    'value'       => 0,
                    'rand'        => $urand,
                    'display'     => false,
                    'entity'      => $entity,
                    'entity_sons' => true,
                    'right'       => 'all',
                    'width'       => '100%',
                ]);
            }
            $names = [];
            foreach ($DB->request(['SELECT' => ['id', 'completename'], 'FROM' => 'glpi_itilcategories']) as $row) {
                $names[(int) $row['id']] = $row['completename'];
            }
            $js = self::script($rand, $names, Client::subject($message), $sender_user['name'] ?? ($sender_email ?? ''), (bool) $sender_user, \Dropdown::getDropdownName('glpi_entities', $entity), $related, $urand);
        }

        // Encaminhar: caixas cadastradas (atalhos), histórico e dados de um envio que falhou (reabre o formulário)
        $can_forward = Rights::canForward();
        $fw_form     = $_SESSION['plugin_mailtoticket_fw_input'] ?? null;
        unset($_SESSION['plugin_mailtoticket_fw_input']);
        $other_boxes = [];
        if ($can_forward) {
            foreach (
                $DB->request([
                    'FROM'  => Mailbox::getTable(),
                    'WHERE' => ['is_active' => 1, ['NOT' => ['id' => $mailbox_id]]] + getEntitiesRestrictCriteria(Mailbox::getTable(), '', '', true),
                    'ORDER' => 'name',
                ]) as $b
            ) {
                if (filter_var($b['login'], FILTER_VALIDATE_EMAIL)) {
                    $other_boxes[] = ['name' => $b['name'], 'email' => $b['login']];
                }
            }
        }
        $subject_plain = Client::subject($message);
        $rp_form       = $_SESSION['plugin_mailtoticket_rp_input'] ?? null;
        unset($_SESSION['plugin_mailtoticket_rp_input']);

        return [
            'can_forward'   => $can_forward,
            'forward_history' => Forward::history($mailbox_id, $key),
            'forward_boxes' => $other_boxes,
            'forward_form'  => ($fw_form ?? []) + [
                'to' => '', 'cc' => '', 'note' => '', 'attachments' => true, 'subject' => Forward::defaultSubject($subject_plain), 'open' => false,
            ],
            'forward_js'    => $can_forward ? self::forwardScript() : '',
            'sender'        => Client::sender(Client::from($message)),
            'reply_form'    => ($rp_form ?? []) + [
                'note_html' => '', 'to' => Forward::replyAddress($message), 'cc' => '', 'note' => '', 'quote' => true, 'subject' => Forward::replySubject($subject_plain), 'open' => false,
            ],
            'mailbox_name'  => $mailbox->fields['name'],
            'subject'       => Client::subject($message),
            'from'          => Client::from($message),
            'to'            => Client::addresses($message, 'to'),
            'cc'            => Client::addresses($message, 'cc'),
            'date'          => ($ts = Client::date($message)) ? date('Y-m-d H:i:s', $ts) : '',
            'body_html'     => $body_html,
            'attachments'   => $attachments,
            'attachments_js' => $attachments ? self::attachmentsScript($attachments) : '',
            'tickets_id'    => $linked['tickets_id'] ?? null,
            'is_followup'   => $linked !== null && $linked['status'] === MailTicket::STATUS_FOLLOWUP,
            'discarded'     => $state !== null && $state['status'] === MailTicket::STATUS_DISCARDED,
            'related'       => $related,
            'category_html' => $category_html,
            'requester_html' => $requester_html,
            'js'            => $js,
            'default_title' => Client::subject($message),
            'can_create'    => Rights::canOpenTicket(),
            'can_discard'   => Rights::canDiscard(),
            'can_purge'     => Rights::canPurge(),
            'key'           => $key,
            'sender_email'  => $sender_email,
            'sender_user'   => $sender_user,
            'self'          => $self,
            'back'          => $back,
            'mailbox_id'    => $mailbox_id,
            'uid'           => $uid,
            'ticket_url'    => Ticket::getFormURL(),
            'base'          => $base,
        ];
    }

    /** Visualizador de anexos em tela cheia (estilo WhatsApp Web): imagem, PDF e texto; os demais oferecem download. */
    private static function attachmentsScript(array $attachments): string
    {
        $items = array_map(static fn (array $a): array => [
            'name' => $a['name'], 'kind' => $a['kind'], 'url' => $a['url'], 'size' => $a['size'],
        ], $attachments);
        $json = json_encode($items, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
        $t    = static fn (string $v): string => json_encode($v, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_UNESCAPED_UNICODE);
        $l_dl = $t(__('Baixar', 'mailtoticket'));
        $l_no = $t(__('Sem pré-visualização para este tipo de arquivo.', 'mailtoticket'));
        $l_pr = $t(__('Anterior', 'mailtoticket'));
        $l_nx = $t(__('Próximo', 'mailtoticket'));
        $l_cl = $t(__('Fechar', 'mailtoticket'));

        return Html::scriptBlock("
            $(function () {
                const items = {$json}, L = {dl: {$l_dl}, none: {$l_no}, prev: {$l_pr}, next: {$l_nx}, close: {$l_cl}};
                let cur = -1;
                const ov = $('<div class=\"mtt-ov\" role=\"dialog\" aria-modal=\"true\">'
                    + '<div class=\"mtt-ov-bar\"><div class=\"mtt-ov-title\"></div><div class=\"mtt-ov-count\"></div>'
                    + '<button type=\"button\" class=\"mtt-ov-btn\" data-act=\"prev\" title=\"' + L.prev + '\"><i class=\"ti ti-chevron-left\"></i></button>'
                    + '<button type=\"button\" class=\"mtt-ov-btn\" data-act=\"next\" title=\"' + L.next + '\"><i class=\"ti ti-chevron-right\"></i></button>'
                    + '<a class=\"mtt-ov-btn mtt-ov-dl\" title=\"' + L.dl + '\"><i class=\"ti ti-download\"></i></a>'
                    + '<button type=\"button\" class=\"mtt-ov-btn\" data-act=\"close\" title=\"' + L.close + '\"><i class=\"ti ti-x\"></i></button></div>'
                    + '<div class=\"mtt-ov-stage\"></div></div>').appendTo(document.body);
                const stage = ov.find('.mtt-ov-stage');

                function show(i) {
                    if (i < 0 || i >= items.length) { return; }
                    cur = i;
                    const it = items[i], dl = it.url + '&download=1';
                    ov.find('.mtt-ov-title').text(it.name);
                    ov.find('.mtt-ov-count').text(items.length > 1 ? (i + 1) + ' / ' + items.length : '');
                    ov.find('.mtt-ov-dl').attr({href: dl, download: it.name});
                    ov.find('[data-act=prev]').prop('disabled', i === 0).toggle(items.length > 1);
                    ov.find('[data-act=next]').prop('disabled', i === items.length - 1).toggle(items.length > 1);
                    stage.empty();
                    if (it.kind === 'image') {
                        stage.append($('<img>').attr({src: it.url, alt: it.name}));
                    } else if (it.kind === 'pdf' || it.kind === 'text') {
                        stage.append($('<iframe>').attr({src: it.url, title: it.name}).addClass(it.kind === 'text' ? 'mtt-ov-text' : ''));
                    } else {
                        stage.append($('<div class=\"mtt-ov-none\"><i class=\"ti ti-file-unknown\"></i><div></div>'
                            + '<a class=\"btn btn-primary\"><i class=\"ti ti-download me-1\"></i>' + L.dl + '</a></div>'));
                        stage.find('.mtt-ov-none div').text(L.none);
                        stage.find('.mtt-ov-none a').attr({href: dl, download: it.name});
                    }
                    ov.addClass('mtt-ov-open');
                }
                function close() { ov.removeClass('mtt-ov-open'); stage.empty(); cur = -1; }

                $(document).on('click', 'a.mtt-att', function (e) {
                    if (e.ctrlKey || e.metaKey || e.shiftKey || e.which === 2) { return; } // abrir em nova aba continua funcionando
                    e.preventDefault();
                    show(parseInt($(this).data('idx'), 10));
                });
                ov.on('click', function (e) {
                    const act = $(e.target).closest('[data-act]').data('act');
                    if (act === 'prev') { show(cur - 1); } else if (act === 'next') { show(cur + 1); }
                    else if (act === 'close' || e.target === ov[0] || e.target === stage[0]) { close(); }
                });
                $(document).on('keydown', function (e) {
                    if (cur < 0) { return; }
                    if (e.key === 'Escape') { close(); } else if (e.key === 'ArrowLeft') { show(cur - 1); } else if (e.key === 'ArrowRight') { show(cur + 1); }
                });
            });
        ");
    }

    /** Painel "Encaminhar": abrir/fechar e atalhos das caixas cadastradas. */
    private static function forwardScript(): string
    {
        return Html::scriptBlock("
            $(function () {
                const panel = $('#mtt_forward'), to = $('#mtt_fw_to'), rpanel = $('#mtt_reply'), rnote = $('#mtt_rp_note');
                $('#mtt_fw_open').on('click', function () { rpanel.hide(); panel.toggle(); if (panel.is(':visible')) { to.trigger('focus'); panel[0].scrollIntoView({behavior: 'smooth', block: 'nearest'}); } });
                $('#mtt_fw_cancel').on('click', function () { panel.hide(); });
                $('#mtt_rp_open').on('click', function () { panel.hide(); rpanel.toggle(); if (rpanel.is(':visible')) { rnote.trigger('focus'); rpanel[0].scrollIntoView({behavior: 'smooth', block: 'nearest'}); } });
                $('#mtt_rp_cancel').on('click', function () { rpanel.hide(); });
                // Editor da resposta: formatação básica; o servidor higieniza o HTML
                $('.mtt-rte-bar button').on('mousedown', function (e) { e.preventDefault(); }).on('click', function () {
                    const cmd = $(this).data('cmd');
                    rnote.trigger('focus');
                    if (cmd === 'createLink') {
                        const url = window.prompt('URL (https://…)', 'https://');
                        if (url && /^(https?:\\/\\/|mailto:)/i.test(url)) { document.execCommand('createLink', false, url); }
                    } else { document.execCommand(cmd, false, null); }
                });
                rnote.on('paste', function (e) {   // cola só texto: evita trazer estilos de outros programas
                    const t = (e.originalEvent.clipboardData || window.clipboardData).getData('text/plain');
                    e.preventDefault(); document.execCommand('insertText', false, t);
                });
                rpanel.on('submit', function (e) {
                    const txt = (rnote[0].innerText || '').trim();
                    if (txt === '') { e.preventDefault(); rnote.trigger('focus'); return; }
                    $('#mtt_rp_note_html').val(rnote.html());
                    $('#mtt_rp_note_text').val(txt);
                });
                $('.mtt-fw-chip').on('click', function () {
                    const addr = $(this).data('email'), cur = to.val().trim();
                    if (cur.split(/[\\s,;]+/).indexOf(addr) === -1) { to.val(cur === '' ? addr : cur.replace(/[,;\\s]+$/, '') + ', ' + addr); }
                    to.trigger('focus');
                });
            });
        ");
    }

    /** JS do formulário: título x categoria, modo (acompanhamento/novo) e resumo do que será criado. */
    private static function script(int $rand, array $names, string $subject, string $requester, bool $is_user, string $entity, ?array $related, int $urand = 0): string
    {
        $j = static fn ($v) => json_encode($v, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_UNESCAPED_UNICODE);
        $names_json = $j($names);
        $subject_j  = $j($subject);
        $req_j      = $j($requester);
        $entity_j   = $j($entity);
        $related_j  = $j($related ? ['id' => $related['id'], 'name' => $related['name']] : null);
        $is_user_j  = $is_user ? 'true' : 'false';

        return Html::scriptBlock("
            $(function () {
                const names = {$names_json}, subject = {$subject_j}, requester = {$req_j},
                      entity = {$entity_j}, related = {$related_j}, isUser = {$is_user_j};
                const usrSel = {$urand} ? $('#dropdown_requester_users_id{$urand}') : $(),
                      pickBox = $('#mtt_requester_picker');
                const sel = $('#dropdown_itilcategories_id{$rand}'), title = $('#mtt_title'),
                      useCat = $('#mtt_use_category'), useReq = $('#mtt_requester'),
                      preview = $('#mtt_preview'), modeBox = $('#mtt_new_fields');
                let edited = false;

                const mode = () => $('input[name=mode]:checked').val() || 'new';
                // destaca visualmente a opção escolhida
                const hasFollowupBox = $('#mtt_followup_opts').length > 0;
                function esc(t) { return $('<div>').text(t).html(); }
                // nome do usuário escolhido no campo de busca ('' se nenhum)
                function pickedName() {
                    if (!usrSel.length || !(parseInt(usrSel.val(), 10) > 0)) { return ''; }
                    const d = usrSel.select2('data');
                    return d && d[0] ? d[0].text : '';
                }

                function applyTitle() {
                    title.val(useCat.is(':checked') && sel.val() > 0 ? (names[sel.val()] || subject) : subject);
                }
                function render() {
                    const followup = mode() === 'followup';
                    modeBox.toggle(!followup);
                    pickBox.toggle(!useReq.is(':checked'));
                    $('#mtt_followup_opts').toggle(followup && hasFollowupBox);
                    $('#mtt_submit_new').toggle(!followup);
                    $('#mtt_submit_followup').toggle(followup);
                    let h;
                    if (followup) {
                        h = '<i class=\"ti ti-message-plus me-1\"></i>Será adicionado como <b>acompanhamento</b> do chamado <b>#' + related.id + '</b> (' + esc(related.name) + ').'
                          + ($('input[name=add_observer]').is(':checked') ? '<br>O remetente (' + esc(requester) + ') será adicionado como <b>observador</b>.' : '');
                    } else {
                        const cat = sel.val() > 0 ? esc(names[sel.val()] || '') : '<span class=\"text-danger\">escolha a categoria</span>';
                        const req = useReq.is(':checked')
                            ? esc(requester) + (isUser ? '' : ' <span class=\"text-muted\">(só e-mail)</span>')
                            : (pickedName()
                                ? esc(pickedName()) + ' <span class=\"text-muted\">(usuário escolhido)</span>'
                                : '<span class=\"text-muted\">nenhum (o remetente não será requerente)</span>');
                        h = '<i class=\"ti ti-ticket me-1\"></i>Será criado: <b>' + esc(title.val() || subject) + '</b><br>'
                          + 'Categoria: ' + cat + ' &middot; Requerente: ' + req + ' &middot; Entidade: ' + esc(entity);
                    }
                    preview.html(h);
                }

                title.on('input', function () { edited = title.val() !== ''; render(); });
                sel.on('change', function () { if (!edited) { applyTitle(); } render(); });
                useCat.on('change', function () { edited = false; applyTitle(); render(); });
                useReq.on('change', render);
                usrSel.on('change', render);
                $('input[name=mode]').on('change', render);
                $('input[name=add_observer]').on('change', render);
                applyTitle();
                render();
            });
        ");
    }
}
