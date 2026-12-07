# E-mail para chamado — Plugin para GLPI

O plugin **E-mail para chamado** (`mailtoticket`) adiciona ao GLPI uma caixa de entrada própria, onde a equipe lê os e-mails das caixas cadastradas e **decide manualmente** o que fazer com cada um: abrir um chamado, anexar como acompanhamento de um chamado existente, responder, encaminhar ou descartar. Diferente do coletor nativo, nenhum e-mail vira chamado automaticamente.

## Funcionalidades

- **Caixas de e-mail por entidade** — cadastro independente do coletor nativo do GLPI, com suporte a IMAP, POP e IMAP OAuth. Cada caixa pode ser recursiva para as entidades filhas
- **Caixa de entrada dentro do GLPI** — lista paginada com abas de situação, busca por texto, filtro por período e filtro de não lidos
  - **Pendentes** — e-mails ainda sem decisão
  - **Vinculados** — e-mails que já viraram chamado ou acompanhamento
  - **Descartados** — e-mails ignorados pela equipe
  - **Todos**
- **Abertura de chamado a partir do e-mail** — usa o mesmo `MailCollector::buildTicket()` do coletor nativo, então requerente, anexos, conteúdo e regras de e-mail do GLPI se comportam da mesma forma
- **Reconhecimento de chamado relacionado** — ao abrir um e-mail, o plugin sugere o chamado ao qual ele provavelmente se refere, para adicioná-lo como acompanhamento (com reabertura, se aplicável). A busca segue esta ordem de confiança:
  1. **Código** — cabeçalhos do GLPI ou número no assunto (`[GLPI #52]`, `[#52]`, `#0000052`, `Chamado 52`...)
  2. **Conversa** — resposta (`In-Reply-To` / `References`) a um e-mail já importado pela caixa
  3. **Assunto** — mesmo assunto de um e-mail já importado (ex.: protocolo do cliente)
  4. **Corpo** — `[GLPI #N]` de uma notificação citada na mensagem

  Só são sugeridos chamados que o usuário tem permissão para ver
- **Responder e encaminhar** — responda ao remetente ou encaminhe o e-mail (com ou sem anexos) a outros endereços, com editor de texto e histórico de envios por mensagem
- **Descartar e restaurar** — tire da fila e-mails que não precisam de chamado, com possibilidade de desfazer
- **Expurgo** — exclusão definitiva do e-mail no servidor, manual ou automática alguns dias após o descarte
- **Visualização de anexos** — pré-visualização de imagens e outros tipos diretamente na tela do e-mail
- **Padrões do chamado** — tipo, urgência e categoria definidos por caixa, com fallback para a configuração da entidade
- **Índice local dos cabeçalhos** — espelho descartável das caixas, mantido por ação automática, que torna a lista, os filtros e os contadores rápidos mesmo em caixas grandes
- **Permissões próprias** — aba no cadastro de perfis com direitos separados para ler, abrir chamado, descartar, gerenciar e excluir definitivamente
- **Sem criação de usuários** — o plugin nunca cria usuários a partir do remetente do e-mail

## Requisitos

| Dependência | Versão |
|---|---|
| GLPI | ≥ 11.0.0 e < 11.1.0 |
| PHP | ≥ 8.2 |

## Instalação

1. Baixe o arquivo `mailtoticket.tar.gz` da última [release](../../releases) e extraia em `<glpi>/marketplace/mailtoticket/` (ou `<glpi>/plugins/mailtoticket/`)
2. No GLPI, vá em **Configurar → Plugins**, localize **E-mail para chamado** e clique em **Instalar** e depois em **Ativar**
3. Na primeira instalação, perfis que já administram a configuração do GLPI recebem automaticamente todos os direitos do plugin. Para os demais, configure as permissões (veja abaixo)
4. Cadastre ao menos uma caixa em **Assistência → E-mail para chamado → Caixas cadastradas**

> Ao desinstalar, as tabelas, os direitos, as ações automáticas e a configuração do plugin são removidos.

## Configuração

### 1 — Permissões

Vá em **Administração → Perfis**, abra o perfil desejado e use a aba **E-mail para chamado**.

| Direito | Permite |
|---|---|
| Ler | Ver as caixas e os e-mails |
| Criar | Abrir chamado a partir de um e-mail, responder e encaminhar para outros endereços |
| Excluir | Descartar e restaurar e-mails |
| Atualizar | Cadastrar caixas e alterar a configuração |
| Excluir definitivamente | Apagar o e-mail do servidor (irreversível) |

Para abrir chamados, o usuário também precisa do direito de criar chamados no GLPI. Além do direito, o acesso a uma caixa depende de o usuário ter acesso à entidade dela.

### 2 — Caixas de e-mail

Vá em **Assistência → E-mail para chamado → Caixas cadastradas** e adicione uma caixa.

| Campo | Descrição |
|---|---|
| Nome | Identificação da caixa na lista |
| Servidor / Login / Senha | Dados de conexão (a senha é criptografada; em branco, mantém a atual) |
| Entidade / Recursiva | Entidade dona da caixa e se as entidades filhas também podem usá-la |
| Ativa | Caixas inativas não aparecem na caixa de entrada |
| Tamanho máximo de anexo | Limite para os anexos importados ao chamado |
| Adicionar *Para* / *Cc* como observadores | Inclui os demais destinatários do e-mail como observadores do chamado |
| Categoria / Tipo / Urgência | Padrões do chamado criado por esta caixa (vazio = usa o padrão da entidade) |

Use o botão de teste para validar a conexão. O resultado da última verificação e o último erro ficam registrados na caixa. Para contas OAuth, a autorização é feita antes em **Configurar → OAuth IMAP**.

### 3 — Configuração por entidade

Vá em **Assistência → E-mail para chamado → Configuração**. Cada opção pode herdar o valor da entidade pai; a entidade raiz sempre tem valores próprios. Para configurar outra entidade, troque a entidade ativa no topo da página.

| Opção | Descrição |
|---|---|
| E-mails por página | Entre 5 e 100 (padrão: 25) |
| Expurgar e-mails descartados após (dias) | Apaga do servidor os e-mails descartados há mais dias que o informado. `0` = nunca (padrão) |
| Tipo | Incidente ou Requisição, aplicado aos chamados criados |
| Urgência | Urgência padrão dos chamados criados |
| Categoria | Categoria ITIL padrão dos chamados criados |

Os padrões de tipo, urgência e categoria podem ser sobrescritos pelas regras de e-mail do GLPI.

### 4 — Ações automáticas

Em **Configurar → Ações automáticas**, o plugin registra duas tarefas (modo externo):

| Ação | Frequência | Função |
|---|---|---|
| `SyncIndex` | 5 minutos | Mantém o índice de e-mails das caixas atualizado (lista, filtros e contadores) |
| `PurgeDiscarded` | Diária | Apaga do servidor os e-mails descartados há mais dias que o configurado |

Verifique se o cron do GLPI está configurado no servidor para que elas sejam executadas.

## Como funciona

```
E-mail chega na caixa
    │
    └─ SyncIndex atualiza o índice local de cabeçalhos
           │
           ▼
   Aparece em "Pendentes" na caixa de entrada
           │
           └─ Usuário abre o e-mail
                  │
                  ├─ Há chamado relacionado? (código → conversa → assunto → corpo)
                  │       └─ Sim  →  adiciona como acompanhamento (reabre se necessário)
                  │
                  ├─ Abrir chamado   →  chamado criado com as regras de e-mail do GLPI
                  │                     e-mail passa para "Vinculados"
                  │
                  ├─ Responder / Encaminhar  →  e-mail enviado, histórico registrado
                  │
                  └─ Descartar       →  e-mail passa para "Descartados"
                                          │
                                          ├─ Restaurar  →  volta para "Pendentes"
                                          └─ Expurgar   →  apagado do servidor
                                                           (manual ou após N dias)
```

## Autor

Matheus Schmidt

## Licença

GPL v2+
