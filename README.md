# 💬 chat-php

Interface web de chat em **PHP**, **JavaScript (ES6+)** e **Vanilla CSS** para conversar com modelos de linguagem (LLMs). O tipo de API é escolhido por um parâmetro no `.env`:

| `API_TYPE` | Protocolo | Para usar com |
| :--- | :--- | :--- |
| `openai` (padrão) | `/v1/chat/completions` e `/v1/models` | OpenAI, vLLM, llama.cpp, LM Studio e o Ollama pela rota `/v1` |
| `ollama` | API nativa: `/api/chat`, `/api/tags`, `/api/ps` e `/api/generate` | Ollama, com carga e descarga de modelos na VRAM pela interface |

Este projeto unifica os antigos `chat-php-openai` e `chat-php-ollama`.

---

## 1. Apresentação

O **`chat-php`** disponibiliza uma interface leve, responsiva e sem dependências de frameworks pesados para interagir com modelos de linguagem locais ou remotos. O foco do projeto é oferecer:

* Escolha entre a API compatível com OpenAI e a API nativa do Ollama por configuração (`API_TYPE`), sem alterar código.
* Streaming fluido de tokens em tempo real via **Server-Sent Events (SSE)** (compatível com cURL ou fallback nativo via socket TCP/SSL direto em ambientes XAMPP sem `php_curl`), com reconstrução de sequências UTF-8 multi-byte fragmentadas entre chunks (preservando emojis de 4 bytes na tela e no banco).
* Renderização Markdown completa (GFM com títulos, listas aninhadas, tabelas com rolagem horizontal, citações, links externos e código inline/bloco) e detecção de corte por limite de tokens (`finish_reason: "length"`) com botão **Continuar resposta**.
* Suporte nativo à visualização de cadeias de raciocínio (*Chain-of-Thought* / *Reasoning*), recolhíveis na interface.
* Telemetria de desempenho em tempo real e consolidada por mensagem (velocidade em `tok/s`, tempo total em segundos e contagem de tokens de prompt e resposta).
* Gerenciamento completo de conversas na barra lateral (**criar**, **renomear** e **excluir** conversas) e botões dedicados para **copiar a resposta completa** ou **copiar trechos de código** com identificação da linguagem.
* Persistência de histórico de conversas, modelos utilizados, métricas de execução e anexos de arquivos em banco de dados **MySQL / MariaDB**, com criação e migração automática de esquema.
* **Anexo de arquivos** nas mensagens (imagens PNG/JPG/WEBP/GIF em modo multimodal, documentos PDF/DOCX/XLSX/PPTX/ODT e arquivos de texto/código/dados) com botão de clipe, *drag-and-drop*, colar da área de transferência (`Ctrl+V`), pré-visualização, lightbox de imagens e download seguro.
* Recuperação de contexto local simplificada (**RAG por palavras-chave**) sobre o histórico da própria conversa.

### Motivação

Este é um projeto pessoal, feito por curiosidade, para o **estudo de LLMs em uso local**; a compatibilidade com provedores remotos é um recurso opcional.

---

## 2. Objetivos

1. **Simplicidade e Leveza em PHP:** Disponibilizar uma camada de apresentação rápida e direta em PHP puro (sem necessidade de Composer ou frameworks complexos), fácil de hospedar em qualquer ambiente Apache/Nginx com MySQL/MariaDB.
2. **Tipo de API Parametrizado:** Atender a servidores compatíveis com OpenAI (`/v1`) e à API nativa do Ollama com o mesmo código e a mesma interface, alterando apenas variáveis de ambiente.
3. **Observabilidade de Inferência:** Medir na própria interface de chat a taxa de geração (`tok/s`), a latência e o volume de tokens gerados a cada turno, armazenando essas métricas no banco de dados para comparação entre modelos.
4. **Inspeção de Raciocínio (*Thinking*):** Separar visualmente o fluxo de pensamento interno do modelo (`reasoning_content`, `reasoning`, `thought` ou blocos `<think>...</think>`) da resposta final apresentada ao usuário.

---

## 3. Arquitetura

A aplicação segue uma arquitetura direta em três camadas (Frontend SPA leve + Backend PHP estruturado + Banco de Dados MySQL/MariaDB), sem camada intermediária de ORM ou abstração orientada a objetos complexa:

```
[Navegador: index.php + script.js + style.css]
       │
       ├── GET/POST api.php?action=...  ──► [MySQL / MariaDB (conversations, messages)]
       │                                ──► openai: GET {OPENAI_BASE_URL}/models (ou /health)
       │                                ──► ollama: GET {OLLAMA_HOST}/api/tags e /api/ps, POST /api/generate
       │
       └── POST chat.php (SSE Stream)   ──► [MySQL / MariaDB (RAG + persistência)]
                                        ──► openai: POST {OPENAI_BASE_URL}/chat/completions
                                        ──► ollama: POST {OLLAMA_HOST}/api/chat
```

### Separação entre Interface PHP e Mecanismo de Inferência

`settings.php` lê o `API_TYPE` e define o endpoint. No modo `ollama`, `ollama.php` monta a requisição nativa e converte cada linha da resposta para o formato de streaming da OpenAI; assim o navegador usa um único parser nos dois modos:

* **O que é independente do provedor:**
  * Persistência de conversas e mensagens (`db.php`, `schema.sql`).
  * Mecanismo de RAG simplificado por palavras-chave no histórico da conversa (`chat.php`).
  * Interface gráfica, renderização de Markdown, realce de sintaxe e exibição de blocos de pensamento e métricas (`index.php`, `script.js`, `style.css`).
* **O que muda conforme o `API_TYPE`:**
  * **`openai`:** `api.php` consulta `GET {OPENAI_BASE_URL}/models` (com fallback para `{ROOT_URL}/health` e `{ROOT_URL}/models` sem o sufixo `/v1`).
  * **`openai`:** `chat.php` envia `POST {OPENAI_BASE_URL}/chat/completions` com `"stream": true` e `"stream_options": {"include_usage": true}`, repassando os chunks SSE ao navegador e interpretando objetos `choices[0].delta` e `usage`.
  * **`ollama`:** `api.php` lista os modelos instalados e os que estão na memória, e troca o modelo carregado. `chat.php` envia `POST {OLLAMA_HOST}/api/chat` com `think`, `keep_alive` e as imagens no campo `images`. Se o modelo não aceitar `think`, a chamada é refeita sem ele.

### Estrutura de Diretórios e Arquivos

```text
chat-php/
├── .env.example        # Modelo de variáveis de ambiente (sem credenciais reais)
├── .gitignore          # Regras de proteção de credenciais, dumps e arquivos locais
├── Dockerfile          # Imagem Docker (PHP 8.4 + Apache + pdo_mysql + curl)
├── LICENSE             # Licença MIT
├── README.md           # Documentação técnica do projeto
├── THIRD_PARTY_NOTICES # Avisos de componentes de terceiros
├── api.php             # Endpoints JSON: histórico (criar/renomear/excluir), status, anexos e modelos
├── attachments.php     # Validação, armazenamento em uploads/, extração de texto (PDF/Office/texto) e montagem multimodal
├── chat.php            # Endpoint de streaming SSE, upload de anexos, RAG simplificado e chamada à API escolhida
├── db.php              # Conexão PDO e auto-migração do banco de dados
├── docker-compose.yml  # Orquestração de containers (chat-app + MariaDB 10.11)
├── index.php           # Interface principal do chat
├── ollama.php          # Integração com a API nativa do Ollama (payload, conversão do stream, modelos na VRAM)
├── schema.sql          # Esquema SQL de referência (tabelas conversations e messages)
├── script.js           # Lógica de frontend, parser de streaming SSE fluido, raciocínio e métricas
├── settings.php        # Leitor nativo de .env e escolha do tipo de API (API_TYPE)
├── style.css           # Estilização dark mode / Glassmorphism
└── test_api.php        # Diagnóstico rápido de conectividade com a API configurada
```

---

## 4. Tecnologias

* **Backend:** PHP 8.4 (compatível com PHP 8.x, utilizando extensões nativas `pdo_mysql`, `curl`, `json`, `mbstring`; sem dependências do Composer).
* **Frontend:** HTML5, Vanilla CSS (Dark Mode / Glassmorphism) e JavaScript ES6+ (`fetch`, `ReadableStream`, `AbortController`).
* **Bibliotecas Client-Side (via CDN):**
  * [Marked.js](https://marked.js.org/) — Renderização de Markdown em tempo real.
  * [DOMPurify](https://github.com/cure53/DOMPurify) (`3.2.4`) — Sanitização do HTML gerado a partir do Markdown.
  * [Highlight.js](https://highlightjs.org/) (`11.9.0`, tema `github-dark`) — Realce de sintaxe em blocos de código com botão de cópia.
  * [FontAwesome](https://fontawesome.com/) (`6.4.0`) e fonte **Inter** (Google Fonts).
* **Banco de Dados:** MySQL 8.0+ ou MariaDB 10.11+.
* **Integrações de Inferência:** Qualquer servidor ou provedor compatível com a API `/v1` da OpenAI (OpenAI remota, vLLM, llama.cpp, LM Studio) ou o Ollama pela API nativa.

---

## 5. Requisitos

* **Ambiente Local (XAMPP / LAMP / WAMP):**
  * PHP `>= 8.0` (recomendado PHP `8.4`, utilizado na configuração de container) com extensões `pdo_mysql`, `curl` e `mbstring` habilitadas.
  * Servidor web Apache (com `mod_rewrite` opcional) ou Nginx.
  * Servidor MySQL ou MariaDB acessível.
* **Mecanismo de Inferência:**
  * Um serviço compatível com a API OpenAI (`/v1`) ou um servidor Ollama, acessível via rede local ou remota.
* **Ambiente Containerizado (Opcional):**
  * Docker e Docker Compose.

---

## 6. Instalação

1. Clone o repositório no diretório do seu servidor web (ex.: `htdocs`):
   ```bash
   git clone https://github.com/marceloaugu/chat-php.git
   cd chat-php
   ```

2. Crie o arquivo `.env` a partir do arquivo de exemplo `.env.example`:
   ```bash
   cp .env.example .env
   ```

3. Ajuste as variáveis no arquivo `.env` conforme o seu ambiente de banco de dados e endpoint de inferência.

4. **Banco de Dados (Automático ou Manual):**
   * **Automático:** Caso o usuário configurado em `DB_USER` possua permissão de `CREATE DATABASE`, o arquivo `db.php` criará automaticamente o banco `chat_app`, as tabelas `conversations` e `messages` e as colunas adicionais (`model` e `metrics`) na primeira requisição. Em bancos novos e existentes, também garante `utf8mb4` (preservando a collation `utf8mb4_*` já utilizada) e `MEDIUMTEXT` em `messages.content` para respostas longas com raciocínio.
   * **Manual:** Caso prefira criar previamente o banco, importe o arquivo `schema.sql`:
     ```bash
     mysql -u root -p < schema.sql
     ```

---

## 7. Configuração

A configuração é realizada por variáveis de ambiente lidas diretamente pelo parser nativo em `settings.php` (a partir do arquivo `.env` na raiz do projeto ou das variáveis de ambiente do sistema/container):

| Variável | Descrição | Valor Padrão | Exemplo (Servidor Local) |
| :--- | :--- | :--- | :--- |
| `API_TYPE` | Tipo de API: `openai` ou `ollama`. Outro valor gera erro | `openai` | `ollama` |
| `OPENAI_BASE_URL` | *(modo `openai`)* URL-base da API compatível com OpenAI (deve incluir `/v1` quando aplicável) | `http://127.0.0.1:11434/v1` | `http://127.0.0.1:8081/v1` ou `http://127.0.0.1:11434/v1` |
| `OPENAI_API_KEY` | *(modo `openai`)* Chave de autenticação (`Bearer Token`). Pode ficar vazia em servidores locais sem autenticação | `ollama` | *(vazio)* ou token da API |
| `OLLAMA_HOST` | *(modo `ollama`)* Endereço do servidor Ollama, sem `/v1` | `http://127.0.0.1:11434` | `http://127.0.0.1:11434` |
| `OLLAMA_NUM_GPU` | *(modo `ollama`)* Camadas enviadas à GPU | *(o Ollama decide)* | `99` |
| `OLLAMA_NUM_CTX` | *(modo `ollama`)* Tamanho do contexto em tokens. Aumente se anexos longos forem cortados | *(o Ollama decide)* | `16384` |
| `API_TIMEOUT` | Segundos sem receber dados do modelo antes de desistir (não limita a duração total da resposta) | `900` | `1800` |
| `API_MAX_TOKENS` | Máximo de tokens de resposta enviados ao modelo (`openai`: `max_tokens`; `ollama`: `options.num_predict`). Útil em servidores com limite padrão baixo (ex.: `1024`), principalmente com raciocínio ativado | *(o servidor decide)* | `4096` |
| `API_REASONING_BUDGET` | *(Pantheon)* Limite de tokens no bloco `<think>` antes de forçar `</think>` (`reasoning_budget`) | *(padrão do modelo)* | `1024` |
| `API_TEMPERATURE` | Temperatura de amostragem (`0` = determinístico/greedy). Valores menores ajudam em tabelas e código | *(o servidor decide)* | `0.5` |
| `API_TOP_P` | Amostragem nucleus (`top_p`) | *(o servidor decide)* | `0.9` |
| `API_TOP_K` | Limite `top_k` (ignorado na OpenAI oficial, que não aceita esse campo) | *(o servidor decide)* | `20` |
| `API_PRESENCE_PENALTY` | Penalidade de presença (`presence_penalty`), útil para evitar loops de repetição (ex.: `1.0`–`1.5` no Qwen3/Pantheon) | *(o servidor decide)* | `1.2` |
| `API_FREQUENCY_PENALTY` | Penalidade de frequência (`frequency_penalty`) | *(o servidor decide)* | `0` |
| `PANTHEON_SESSION_CACHE` | *(Pantheon)* Habilita *prefix cache* por conversa via `session_id`/`X-Session-Id`/`think_history` (`0` para desativar) | `1` | `0` |
| `DB_HOST` | Host do banco de dados MySQL/MariaDB | `localhost` | `localhost` |
| `DB_NAME` | Nome do banco de dados da aplicação | `chat_app` | `chat_app` |
| `DB_USER` | Usuário do banco de dados | `ubuntu` | Seu usuário MySQL/MariaDB |
| `DB_PASS` | Senha do banco de dados | *(vazio)* | Definida exclusivamente no `.env` |

### Exemplos de Configuração por Provedor (`.env`)

* **Ollama pela API nativa:**
  ```env
  API_TYPE=ollama
  OLLAMA_HOST=http://127.0.0.1:11434
  ```

* **Servidor Local Compatível com OpenAI (ex.: porta 8081):**
  ```env
  API_TYPE=openai
  OPENAI_BASE_URL=http://127.0.0.1:8081/v1
  OPENAI_API_KEY=
  ```

* **Ollama via Endpoint Compatível com OpenAI (`/v1`):**
  ```env
  API_TYPE=openai
  OPENAI_BASE_URL=http://127.0.0.1:11434/v1
  OPENAI_API_KEY=ollama
  ```

* **API Remota da OpenAI:**
  ```env
  API_TYPE=openai
  OPENAI_BASE_URL=https://api.openai.com/v1
  OPENAI_API_KEY=sk-proj-sua_chave_aqui
  ```

### Parâmetros de Inferência e Contexto no Código (`chat.php`)

* **Janela de Histórico Recente:** Envia as últimas **6 mensagens** da conversa ativa (`ORDER BY id DESC LIMIT 6`), removendo blocos `<think>...</think>` de turnos anteriores para economizar tokens de contexto.
* **RAG Simplificado Local:** Extrai palavras com mais de 3 caracteres do prompt atual e busca até **3 mensagens anteriores** na mesma conversa (`LIKE %palavra%`), excluindo os IDs já presentes no histórico recente (`id NOT IN (...)`) para evitar duplicação de contexto, e injeta o resultado na mensagem de sistema (`role: system` ou `role: developer` para modelos `o1`/`o3`).
* **Formatação e Reconstrução UTF-8 no Stream SSE:** O prompt de sistema orienta respostas em Markdown bem estruturado (títulos, listas, negrito, blocos de código com linguagem e tabelas GFM válidas). Durante o streaming, `chat.php` recombina bytes UTF-8 partidos entre chunks SSE, higieniza caracteres de substituição/seletores órfãos (`U+FFFD`/`U+FE0F`) e registra `finish_reason`/`done_reason` nas métricas.
* **Limite de Tokens de Saída (`API_MAX_TOKENS`):** Quando definido com valor maior que `0`, é enviado como `max_tokens` no modo `openai` e `options.num_predict` no modo `ollama`. Quando omitido ou `0`, o servidor decide o limite.
* **Controle de Raciocínio (`think`):**
  * Quando ativado no botão **Raciocínio ON**, instrui o sistema como assistente analítico e, para modelos da série `o1`/`o3`, define `"reasoning_effort": "medium"`.
  * Quando desativado (**Raciocínio OFF**), instrui o modelo a responder de forma concisa e sem raciocínio prévio (e define `"reasoning_effort": "low"` na série `o1`/`o3`).
* **Amostragem e Penalidades (`temperature`, `top_p`, `top_k`, `presence_penalty`, `frequency_penalty`):** Omitidos por padrão (delegando ao servidor os valores padrão de cada modelo), mas configuráveis opcionalmente no `.env` via `API_TEMPERATURE`, `API_TOP_P`, `API_TOP_K`, `API_PRESENCE_PENALTY` e `API_FREQUENCY_PENALTY` (ignorados na série `o1`/`o3`/`o4` da OpenAI; `top_k` também não é enviado para `api.openai.com`).

---

## 8. Execução

### Opção A: Servidor Web Local (Apache / XAMPP)

1. Certifique-se de que o Apache, o MySQL/MariaDB e o servidor de inferência estejam em execução.
2. (Opcional) Teste a comunicação direta do PHP com a API configurada executando no terminal ou abrindo no navegador (`http://localhost/chat-php/test_api.php`):
   ```bash
   php test_api.php
   ```
3. Acesse no navegador:
   ```text
   http://localhost/chat-php/
   ```
4. Verifique no canto inferior esquerdo da barra lateral se o indicador apresenta **Online** acompanhado do endereço do endpoint configurado.
5. Selecione o modelo desejado no menu superior (os modelos retornados por `/v1/models` são selecionados automaticamente no grupo **Modelos Disponíveis na API (/v1/models)**) e envie sua mensagem. No modo `ollama`, a lista separa os modelos instalados (🚀 indica o que está na memória) dos sugeridos, e a escolha carrega o modelo na VRAM e descarrega os demais.

### Opção B: Docker Compose

1. Confira as variáveis de ambiente no arquivo `docker-compose.yml` (por padrão, `API_TYPE=openai` apontando para `http://host.docker.internal:8081/v1`). Um arquivo `.env` na pasta do projeto é copiado para a imagem e tem prioridade sobre essas variáveis.
2. Suba os containers:
   ```bash
   docker compose up -d --build
   ```
3. Acesse `http://localhost:8080/index.php`.

---

## 9. Integração com APIs e Compatibilidade

| Característica | `API_TYPE=openai` | `API_TYPE=ollama` |
| :--- | :--- | :--- |
| **Endpoint de Chat** | `POST {OPENAI_BASE_URL}/chat/completions` | `POST {OLLAMA_HOST}/api/chat` |
| **Listagem de Modelos** | `GET {OPENAI_BASE_URL}/models` (status com fallback em `/health`) | `GET {OLLAMA_HOST}/api/tags` |
| **Modelos na memória** | Não disponível no protocolo | `GET /api/ps` e `POST /api/generate` |
| **Formato do Stream** | SSE (`data: {...}` + `data: [DONE]`) | NDJSON, convertido para SSE por `ollama.php` |
| **Raciocínio** | `delta.reasoning_content`, `delta.reasoning`, `delta.thought` ou `<think>` | `message.thinking` ou `<think>` |
| **Métricas de Uso** | Objeto `usage`; velocidade medida pela aplicação | Contagens e durações medidas pelo Ollama |
| **Imagens anexadas** | Partes `image_url` | Campo `images` (exige modelo com visão) |

### Provedores e Motores Compatíveis (`API_TYPE=openai`)

| Provedor / Motor | Endpoint Base (`OPENAI_BASE_URL`) | Situação | Observações Técnicas |
| :--- | :--- | :--- | :--- |
| **OpenAI Remota** | `https://api.openai.com/v1` | **Compatível mediante configuração** | Basta configurar `OPENAI_BASE_URL` e `OPENAI_API_KEY`. Suporta `Bearer` token, `stream_options.include_usage`, papel `developer` e `reasoning_effort`. |
| **Ollama (API `/v1`)** | `http://127.0.0.1:11434/v1` | **Compatível mediante configuração** | Funciona diretamente utilizando a camada de compatibilidade OpenAI do Ollama (`/v1/chat/completions` e `/v1/models`). |
| **Pantheon (`pantheon serve`)** | `http://<host>:<porta>/v1` | **Integração nativa automática** | Detectado por `owned_by: "pantheon"` em `/v1/models`. Envia `session_id` (`X-Session-Id`) para *prefix cache*, `enable_thinking`, `think_history: "drop_last"` (quando anunciado) e `reasoning_budget` (`API_REASONING_BUDGET`), exibe `cached_tokens`/`kv_used`/`kv_cap`/`resume` no tooltip e avisa em `repetition_loop`. Como o `pantheon serve` aceita apenas `content` em string por HTTP (sem visão nativa), imagens não são enviadas como `image_url`; se `tesseract` estiver instalado no servidor, o texto é extraído via OCR. |
| **vLLM / llama.cpp (`llama-server`) / LM Studio / Local** | `http://<host>:<porta>/v1` | **Compatível mediante configuração** | Suporta qualquer servidor compatível com o contrato `/v1`, incluindo fallback de verificação de status em `/health` e `/models`. |

---

## 10. Exemplos de Uso (`API_TYPE=openai`)

### 1. Verificação de Status e Modelos (`GET /v1/models`)

Quando a página é carregada, `api.php?action=list_models` consulta `GET {OPENAI_BASE_URL}/models`:

```http
GET /v1/models HTTP/1.1
Host: api.openai.com
Content-Type: application/json
```

Resposta esperada do servidor compatível com OpenAI:

```json
{
  "object": "list",
  "data": [
    {
      "id": "gpt-4o",
      "object": "model",
      "created": 1730000000,
      "owned_by": "openai"
    }
  ]
}
```

### 2. Requisição de Chat com Streaming (`POST /v1/chat/completions`)

Gerada por `chat.php` ao enviar uma mensagem:

```json
{
  "model": "deepseek-r1",
  "messages": [
    {
      "role": "system",
      "content": "Você é um assistente prestativo e inteligente."
    },
    {
      "role": "user",
      "content": "Explique como funciona o streaming via Server-Sent Events (SSE)."
    }
  ],
  "stream": true,
  "stream_options": {
    "include_usage": true
  }
}
```

### 3. Fluxo de Resposta SSE Processado por `chat.php` e `script.js`

```text
data: {"id":"chatcmpl-1","object":"chat.completion.chunk","choices":[{"index":0,"delta":{"reasoning_content":"Estruturando a explicação sobre o protocolo HTTP e eventos unidirecionais..."},"finish_reason":null}]}

data: {"id":"chatcmpl-1","object":"chat.completion.chunk","choices":[{"index":0,"delta":{"content":"O **Server-Sent Events (SSE)** permite que o servidor envie atualizações contínuas ao navegador por uma única conexão HTTP..."},"finish_reason":null}]}

data: {"id":"chatcmpl-1","object":"chat.completion.chunk","choices":[],"usage":{"prompt_tokens":34,"completion_tokens":180,"total_tokens":214}}

data: [DONE]
```

Ao final do stream, `chat.php` persiste no banco de dados o raciocínio encapsulado em `<think>...</think>` junto ao conteúdo final e grava na coluna `metrics`:

```json
{
  "eval_count": 180,
  "prompt_eval_count": 34,
  "total_tokens": 214,
  "total_sec": 9.12,
  "tok_per_sec": 19.7,
  "finish_reason": "stop"
}
```

---

## 11. Solução de Problemas (Troubleshooting)

* **Indicador exibe `Offline` na barra lateral:**
  * Verifique se o servidor está em execução no endereço definido em `OPENAI_BASE_URL` ou `OLLAMA_HOST`, conforme o `API_TYPE`.
  * Execute `php test_api.php` no terminal (ou acesse `http://localhost/chat-php/test_api.php`) para verificar o código HTTP retornado ao PHP, se a extensão `cURL` está ativa (ou usando o fallback nativo via PHP Streams) e a lista JSON de modelos.
  * Teste manualmente no terminal: `curl http://127.0.0.1:8081/v1/models` (ou a porta correspondente ao seu servidor, como `11434` no Ollama: `curl http://127.0.0.1:11434/v1/models`).
  * Se a aplicação PHP estiver rodando dentro de um container Docker e o servidor de inferência estiver no host, utilize `http://host.docker.internal:<porta>` (com `/v1` no modo `openai`) em vez de `127.0.0.1`.
* **Erro `Erro ao conectar ou configurar o banco de dados`:**
  * Confirme se o serviço MySQL/MariaDB está ativo e se as credenciais `DB_HOST`, `DB_USER` e `DB_PASS` no arquivo `.env` estão corretas.
* **Imagens anexadas no Pantheon não são analisadas visualmente:**
  * O endpoint HTTP `pantheon serve` aceita apenas `content` como string (o encoder de visão existe apenas na API em C). Quando o `chat-php` detecta `owned_by: "pantheon"`, ele exibe um aviso ao anexar imagem, não envia o array `image_url` (evitando que o Pantheon zere a mensagem inteira) e tenta extrair o texto da imagem via **OCR (`tesseract`)** se instalado no servidor. Para análise visual real, utilize um modelo multimodal em um servidor que aceite `image_url` (ex.: `ollama` com `qwen2.5vl`/`llava`, `llama-server --mmproj` ou OpenAI `gpt-4o`).
* **Respostas cortadas no meio (ex.: por volta de 1024 tokens ou no meio de tabelas):**
  * Servidores compatíveis com OpenAI (como **Pantheon**, `vLLM` ou `llama-server`) podem aplicar um `max_tokens` padrão baixo quando o cliente omite esse campo — e em modelos de raciocínio esse limite soma o bloco `<think>` mais a resposta final. Defina `API_MAX_TOKENS=4096` (ou `8192`) no `.env` e/ou clique no botão **Continuar resposta** exibido quando o servidor retorna `finish_reason: "length"`.
* **Erro de tempo esgotado ao enviar um arquivo:**
  * O modelo precisa ler o arquivo inteiro antes do primeiro token (até 60.000 caracteres por anexo), o que pode levar vários minutos sem GPU. Aumente `API_TIMEOUT` no `.env`, envie um arquivo menor ou use um modelo mais leve.
* **Streaming não aparece token a token (resposta chega toda de uma vez):**
  * Verifique se há proxy reverso (Nginx/Cloudflare) ou buffer de saída do PHP/Apache retendo pacotes. O arquivo `chat.php` já define `zlib.output_compression=Off`, `output_buffering=Off`, `X-Accel-Buffering: no` e envia 2 KB de padding inicial SSE.
* **Botão `Raciocínio ON/OFF` não aparece para um modelo customizado:**
  * O seletor exibe o botão automaticamente para modelos cujo identificador contenha `o1`, `o3`, `r1`, `deepseek-r1`, `qwq`, `marco-o1`, `reasoner` ou `reasoning`. Para modelos com outros nomes que emitam `<think>...</think>` ou `reasoning_content`, a caixa de pensamento continuará sendo renderizada normalmente sempre que o modelo enviar tokens de raciocínio.

---

## 12. Limitações Conhecidas

1. **Gerenciamento de VRAM via UI:** Disponível só com `API_TYPE=ollama`. No modo `openai`, `list_running_models` e `run_model` apenas retornam sucesso, pois o protocolo padrão OpenAI `/v1` não define endpoints para carregar ou descarregar modelos explicitamente na VRAM.
2. **RAG Simplificado:** A busca contextual utiliza correspondência lexical (`SQL LIKE`) sobre mensagens anteriores da mesma conversa, não utilizando banco de dados vetorial ou embeddings.

---

## 13. Segurança

Este projeto foi pensado para **uso local ou em rede confiável** e não deve ser exposto diretamente à internet:

* **Sem autenticação:** `api.php` e `chat.php` não exigem login. Quem acessar a aplicação pode ler e apagar conversas e usar o servidor de inferência configurado. Se precisar de acesso remoto, proteja-a com VPN ou com um proxy reverso autenticado.
* **Credenciais do Docker:** as senhas de `docker-compose.yml` são apenas exemplos, e a porta `3306` do banco fica publicada no host. Troque as senhas e remova essa publicação fora do ambiente local.
* **Conteúdo gerado:** as respostas do modelo são tratadas como não confiáveis e sanitizadas com DOMPurify antes de serem exibidas.

---

## 14. Licença

Distribuído sob a [licença MIT](LICENSE). Os avisos de componentes de terceiros embutidos no código estão em [`THIRD_PARTY_NOTICES`](THIRD_PARTY_NOTICES).
