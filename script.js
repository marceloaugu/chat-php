// Tipo de API definido no servidor (API_TYPE no .env): 'openai' ou 'ollama'
const IS_OLLAMA = window.CHAT_API_TYPE === 'ollama';
// Cada tipo de API guarda o seu último modelo escolhido
const SELECTED_MODEL_KEY = IS_OLLAMA ? 'selectedModelOllama' : 'selectedModel';

let currentConversationId = null;
let currentAbortController = null;
let currentTypewriterTask = null;
let installedModelsGlobal = [];
let serverModelsMeta = {};
let reasoningEnabled = localStorage.getItem('reasoningEnabled') !== 'false'; // Padrão: ativado

// Estado e configurações de anexos
const MAX_ATTACHMENTS = 5;
const MAX_ATTACHMENT_SIZE = 10 * 1024 * 1024; // 10 MB
const ALLOWED_IMAGE_EXTS = ['png', 'jpg', 'jpeg', 'webp', 'gif'];
const ALLOWED_IMAGE_MIMES = ['image/png', 'image/jpeg', 'image/jpg', 'image/webp', 'image/gif'];
const ALLOWED_DOC_EXTS = ['pdf', 'docx', 'xlsx', 'pptx', 'odt'];
const ALLOWED_TEXT_EXTS = [
    'txt', 'md', 'markdown', 'csv', 'tsv', 'json', 'jsonl', 'xml', 'yaml', 'yml',
    'log', 'ini', 'conf', 'cfg', 'sql', 'html', 'htm', 'css', 'scss',
    'js', 'mjs', 'cjs', 'ts', 'tsx', 'jsx', 'php', 'py', 'java',
    'c', 'h', 'cpp', 'hpp', 'cs', 'go', 'rs', 'rb', 'sh', 'bash',
    'bat', 'cmd', 'ps1', 'toml', 'env', 'diff', 'patch', 'r', 'swift', 'kt', 'lua', 'pl'
];
let pendingAttachments = [];
let activeMessageObjectUrls = [];
let attachmentToastTimer = null;
let dragDepth = 0;

function formatFileSize(bytes) {
    const b = Number(bytes) || 0;
    if (b < 1024) return `${b} B`;
    if (b < 1048576) return `${(b / 1024).toFixed(1).replace('.', ',')} KB`;
    return `${(b / 1048576).toFixed(1).replace('.', ',')} MB`;
}

function getFileExtension(filename) {
    if (!filename || typeof filename !== 'string') return '';
    const idx = filename.lastIndexOf('.');
    return idx >= 0 ? filename.slice(idx + 1).toLowerCase() : '';
}

function getFileIconClass(filename, mimeType) {
    const ext = getFileExtension(filename);
    const mime = (mimeType || '').toLowerCase();
    if (ALLOWED_IMAGE_MIMES.includes(mime) || ALLOWED_IMAGE_EXTS.includes(ext)) return 'fa-regular fa-file-image';
    if (ext === 'pdf' || mime === 'application/pdf') return 'fa-regular fa-file-pdf';
    if (ext === 'docx' || ext === 'odt') return 'fa-regular fa-file-word';
    if (ext === 'xlsx' || ext === 'csv' || ext === 'tsv') return 'fa-regular fa-file-excel';
    if (ext === 'pptx') return 'fa-regular fa-file-powerpoint';
    if (['js', 'mjs', 'cjs', 'ts', 'tsx', 'jsx', 'php', 'py', 'java', 'c', 'h', 'cpp', 'hpp', 'cs', 'go', 'rs', 'rb', 'sh', 'bash', 'bat', 'cmd', 'ps1', 'html', 'htm', 'css', 'scss', 'sql', 'json', 'jsonl', 'xml', 'yaml', 'yml', 'toml', 'r', 'swift', 'kt', 'lua', 'pl'].includes(ext)) {
        return 'fa-regular fa-file-code';
    }
    return 'fa-regular fa-file-lines';
}

function isAllowedAttachmentFile(file) {
    const ext = getFileExtension(file.name);
    if (ext === 'svg') {
        return { ok: false, reason: `Arquivos SVG não são permitidos por segurança ("${file.name}").` };
    }
    if (ALLOWED_IMAGE_EXTS.includes(ext)) {
        if (file.type && !ALLOWED_IMAGE_MIMES.includes(file.type.toLowerCase())) {
            return { ok: false, reason: `Formato de imagem inválido: "${file.name}".` };
        }
        return { ok: true, type: 'image' };
    }
    if (ALLOWED_DOC_EXTS.includes(ext)) {
        return { ok: true, type: 'document' };
    }
    if (ALLOWED_TEXT_EXTS.includes(ext)) {
        return { ok: true, type: 'text' };
    }
    return {
        ok: false,
        reason: `Tipo de arquivo não suportado: "${file.name}".`
    };
}

function showAttachmentNotice(message) {
    const toast = document.getElementById('attachment-toast');
    if (!toast) {
        alert(message);
        return;
    }
    toast.textContent = message;
    toast.classList.add('visible');
    if (attachmentToastTimer) clearTimeout(attachmentToastTimer);
    attachmentToastTimer = setTimeout(() => {
        toast.classList.remove('visible');
    }, 4000);
}

function revokeActiveMessageObjectUrls() {
    activeMessageObjectUrls.forEach(url => {
        try { URL.revokeObjectURL(url); } catch (_) {}
    });
    activeMessageObjectUrls = [];
}

function getModelMeta(modelId) {
    if (!modelId) return null;
    const name = String(modelId).toLowerCase().trim();
    return serverModelsMeta[modelId] || serverModelsMeta[name] || null;
}

function isPantheonModel(modelId) {
    if (IS_OLLAMA || !modelId) return false;
    const meta = getModelMeta(modelId);
    return !!(meta && String(meta.owned_by || '').toLowerCase() === 'pantheon');
}

function addFilesToQueue(fileList) {
    if (!fileList || fileList.length === 0) return;
    const files = Array.from(fileList);
    let warnings = [];
    let addedImage = false;

    for (const file of files) {
        if (pendingAttachments.length >= MAX_ATTACHMENTS) {
            warnings.push(`Limite máximo de ${MAX_ATTACHMENTS} arquivos por mensagem atingido.`);
            break;
        }
        if (file.size <= 0) {
            warnings.push(`O arquivo "${file.name}" está vazio.`);
            continue;
        }
        if (file.size > MAX_ATTACHMENT_SIZE) {
            warnings.push(`"${file.name}" excede o limite de ${formatFileSize(MAX_ATTACHMENT_SIZE)}.`);
            continue;
        }
        const check = isAllowedAttachmentFile(file);
        if (!check.ok) {
            warnings.push(check.reason);
            continue;
        }

        const id = `${Date.now()}_${Math.random().toString(36).slice(2, 9)}`;
        const objectUrl = check.type === 'image' ? URL.createObjectURL(file) : null;
        pendingAttachments.push({
            id,
            file,
            name: file.name || 'anexo',
            size: file.size,
            mimeType: file.type || (check.type === 'image' ? 'image/png' : 'application/octet-stream'),
            type: check.type,
            objectUrl
        });
        if (check.type === 'image') {
            addedImage = true;
        }
    }

    renderAttachmentPreview();
    if (warnings.length > 0) {
        showAttachmentNotice(warnings[0]);
    } else if (addedImage) {
        const select = document.getElementById('model-select');
        const currentModel = select ? select.value : '';
        if (isPantheonModel(currentModel)) {
            showAttachmentNotice('Aviso: o Pantheon HTTP não suporta visão nativa. Se tesseract estiver instalado no servidor, o texto da imagem será extraído via OCR.');
        }
    }
}

function removePendingAttachment(id) {
    const idx = pendingAttachments.findIndex(item => item.id === id);
    if (idx === -1) return;
    const [removed] = pendingAttachments.splice(idx, 1);
    if (removed && removed.objectUrl) {
        try { URL.revokeObjectURL(removed.objectUrl); } catch (_) {}
    }
    renderAttachmentPreview();
}

function clearPendingAttachments(revokeUrls = true) {
    if (revokeUrls) {
        pendingAttachments.forEach(item => {
            if (item.objectUrl) {
                try { URL.revokeObjectURL(item.objectUrl); } catch (_) {}
            }
        });
    }
    pendingAttachments = [];
    renderAttachmentPreview();
}

function renderAttachmentPreview() {
    const container = document.getElementById('attachment-preview-list');
    if (!container) return;

    container.innerHTML = '';
    if (pendingAttachments.length === 0) {
        container.style.display = 'none';
        return;
    }

    container.style.display = 'flex';
    pendingAttachments.forEach(item => {
        const chip = document.createElement('div');
        chip.className = 'attachment-preview-item';

        if (item.type === 'image' && item.objectUrl) {
            const img = document.createElement('img');
            img.className = 'attachment-preview-thumb';
            img.src = item.objectUrl;
            img.alt = item.name;
            img.style.cursor = 'zoom-in';
            img.onclick = () => openImageLightbox(item.objectUrl, item.name);
            chip.appendChild(img);
        } else {
            const iconWrap = document.createElement('div');
            iconWrap.className = 'attachment-preview-icon';
            const icon = document.createElement('i');
            icon.className = getFileIconClass(item.name, item.mimeType);
            iconWrap.appendChild(icon);
            chip.appendChild(iconWrap);
        }

        const meta = document.createElement('div');
        meta.className = 'attachment-preview-meta';

        const nameEl = document.createElement('span');
        nameEl.className = 'attachment-preview-name';
        nameEl.textContent = item.name;
        nameEl.title = item.name;

        const sizeEl = document.createElement('span');
        sizeEl.className = 'attachment-preview-size';
        sizeEl.textContent = formatFileSize(item.size);

        meta.appendChild(nameEl);
        meta.appendChild(sizeEl);
        chip.appendChild(meta);

        const removeBtn = document.createElement('button');
        removeBtn.type = 'button';
        removeBtn.className = 'attachment-remove-btn';
        removeBtn.title = 'Remover anexo';
        removeBtn.innerHTML = '&times;';
        removeBtn.onclick = () => removePendingAttachment(item.id);
        chip.appendChild(removeBtn);

        container.appendChild(chip);
    });
}

function openImageLightbox(src, caption = '') {
    const modal = document.getElementById('image-lightbox');
    const img = document.getElementById('lightbox-img');
    const cap = document.getElementById('lightbox-caption');
    if (!modal || !img) return;
    img.src = src;
    img.alt = caption || '';
    if (cap) cap.textContent = caption || '';
    modal.style.display = 'flex';
}

function closeImageLightbox() {
    const modal = document.getElementById('image-lightbox');
    const img = document.getElementById('lightbox-img');
    if (!modal) return;
    modal.style.display = 'none';
    if (img) img.src = '';
}

const OPENAI_TARGET_MODELS = [
    { name: 'GPT-4o', id: 'gpt-4o', reasoning: false },
    { name: 'GPT-4o Mini', id: 'gpt-4o-mini', reasoning: false },
    { name: 'o3-mini', id: 'o3-mini', reasoning: true },
    { name: 'o1', id: 'o1', reasoning: true },
    { name: 'o1-mini', id: 'o1-mini', reasoning: true },
    { name: 'GPT-4 Turbo', id: 'gpt-4-turbo', reasoning: false },
    { name: 'GPT-3.5 Turbo', id: 'gpt-3.5-turbo', reasoning: false },
    { name: 'DeepSeek-R1 (OpenAI/Local)', id: 'deepseek-r1:8b', reasoning: true },
    { name: 'Qwen 3 / 3.6 (Reasoning)', id: 'qwen36', reasoning: true }
];

const OLLAMA_TARGET_MODELS = [
    { name: 'Llama 3 (8B)', id: 'llama3', reasoning: false },
    { name: 'Llama 3.1 (8B)', id: 'llama3.1', reasoning: false },
    { name: 'Llama 3.2 (1B)', id: 'llama3.2:1b', reasoning: false },
    { name: 'Llama 3.2 (3B)', id: 'llama3.2:3b', reasoning: false },
    { name: 'Phi-3 Mini (3.8B)', id: 'phi3:mini', reasoning: false },
    { name: 'Phi-3.5 Mini (3.8B)', id: 'phi3.5', reasoning: false },
    { name: 'Mistral v0.3 (7B)', id: 'mistral:v0.3', reasoning: false },
    { name: 'DeepSeek-R1 (1.5B)', id: 'deepseek-r1:1.5b', reasoning: true },
    { name: 'DeepSeek-R1 (7B)', id: 'deepseek-r1:7b', reasoning: true },
    { name: 'DeepSeek-R1 (8B)', id: 'deepseek-r1:8b', reasoning: true },
    { name: 'Gemma 2 (2B)', id: 'gemma2:2b', reasoning: false },
    { name: 'Gemma 2 (9B)', id: 'gemma2:9b', reasoning: false },
    { name: 'Qwen 2.5 (7B)', id: 'qwen2.5:7b', reasoning: false }
];

const TARGET_MODELS = IS_OLLAMA ? OLLAMA_TARGET_MODELS : OPENAI_TARGET_MODELS;

// Compara nomes de modelos ignorando maiúsculas e o sufixo ":latest" do Ollama
function normalizeModelName(name) {
    return (name || '').toLowerCase().trim().replace(/:latest$/, '');
}

function isReasoningModel(modelId) {
    if (!modelId) return false;
    const name = modelId.toLowerCase().trim();

    // 1. Verifica metadados retornados diretamente pelo servidor em /v1/models (ex: Pantheon / vLLM / Ollama)
    const meta = serverModelsMeta[modelId] || serverModelsMeta[name];
    if (meta && typeof meta === 'object') {
        if (
            meta.tool_choice_required_with_thinking === true ||
            meta.thinking === true ||
            meta.reasoning === true ||
            meta.supports_thinking === true ||
            meta.supports_reasoning === true ||
            (Array.isArray(meta.capabilities) && meta.capabilities.includes('thinking')) ||
            (meta.capabilities && (meta.capabilities.thinking === true || meta.capabilities.reasoning === true))
        ) {
            return true;
        }
    }

    // 2. Verifica explicitamente na lista pré-configurada
    const target = TARGET_MODELS.find(t => t.id.toLowerCase() === name || t.id.toLowerCase().replace(/:latest$/, '') === name.replace(/:latest$/, ''));
    if (target && typeof target.reasoning === 'boolean') {
        return target.reasoning;
    }

    // 3. Padrões conhecidos de modelos com raciocínio integrado (OpenAI o1/o3/o4, DeepSeek-R1, Qwen3/QwQ, etc.)
    return name.startsWith('o1') ||
           name.startsWith('o3') ||
           name.startsWith('o4') ||
           name.includes('deepseek-r1') ||
           name.includes('qwen3') ||
           name.includes('qwen-3') ||
           name.includes('qwq') ||
           name.includes('marco-o1') ||
           name.includes('phi-4-reasoning') ||
           name.includes('glm-z1') ||
           name.includes('cogito') ||
           name.includes('reasoner') ||
           name.includes('reasoning') ||
           name.includes('thinking') ||
           /\bo[134]\b/.test(name) ||
           /\br1\b/.test(name);
}

function updateReasoningUI() {
    const btn = document.getElementById('think-toggle-btn');
    const label = document.getElementById('think-toggle-label');
    if (!btn || !label) return;
    
    const select = document.getElementById('model-select');
    const currentModel = select ? select.value : '';
    const supportsReasoning = isReasoningModel(currentModel);
    
    if (!supportsReasoning) {
        // Modelo não suporta raciocínio -> oculta o botão da interface
        btn.style.display = 'none';
        btn.disabled = true;
        return;
    }
    
    // Modelo suporta raciocínio -> exibe o botão e aplica o estado ativo/inativo
    btn.style.display = 'inline-flex';
    btn.disabled = false;
    
    if (reasoningEnabled) {
        btn.classList.add('active');
        btn.title = "Raciocínio ativado (Chain-of-Thought). Clique para desativar e obter respostas diretas e rápidas.";
        label.innerText = "Raciocínio ON";
    } else {
        btn.classList.remove('active');
        btn.title = "Raciocínio desativado. Clique para ativar o processo de pensamento.";
        label.innerText = "Raciocínio OFF";
    }
}

function toggleReasoning() {
    reasoningEnabled = !reasoningEnabled;
    localStorage.setItem('reasoningEnabled', reasoningEnabled ? 'true' : 'false');
    updateReasoningUI();
}

const SEND_ICON = '<svg width="16" height="16" viewBox="0 0 16 16" fill="white"><path d="M15.854.146a.5.5 0 0 1 .11.54l-5.819 14.547a.75.75 0 0 1-1.329.124l-3.178-4.995L.643 7.184a.75.75 0 0 1 .124-1.33L15.314.037a.5.5 0 0 1 .54.109zM6.637 10.07l7.494-7.494-4.747 4.747L6.637 10.07z"/></svg>';
const STOP_ICON = '<svg width="16" height="16" viewBox="0 0 16 16" fill="white"><rect x="3" y="3" width="10" height="10" rx="1"/></svg>';

function escapeHtml(text) {
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML;
}

if (typeof marked !== 'undefined' && typeof marked.setOptions === 'function') {
    marked.setOptions({ gfm: true, breaks: true });
}

function normalizeMarkdownFences(text) {
    if (!text || (!text.includes('```') && !text.includes('~~~'))) return text;

    const lines = String(text).replace(/\r\n?/g, '\n').split('\n');
    const out = [];

    let inCode = false;
    let fenceChar = '';
    let fenceLen = 0;
    let codeLang = '';

    const escapeRe = (ch) => ch.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

    for (const line of lines) {
        if (!inCode) {
            const openMatch = line.match(/^[ ]{0,3}(`{3,}|~{3,})([^\n]*)$/);
            if (openMatch) {
                const char = openMatch[1][0];
                const info = openMatch[2];
                if (char !== '`' || !info.includes('`')) {
                    inCode = true;
                    fenceChar = char;
                    fenceLen = openMatch[1].length;
                    const firstToken = info.trim().split(/\s+/)[0] || '';
                    codeLang = firstToken.toLowerCase();
                }
                out.push(line);
                continue;
            }

            const attachedOpenMatch = line.match(/^([^`\n]*\S)[ \t]*(`{3,})([a-zA-Z0-9_+#.-]+)[ \t]*$/);
            if (attachedOpenMatch) {
                out.push(attachedOpenMatch[1]);
                out.push(attachedOpenMatch[2] + attachedOpenMatch[3]);
                inCode = true;
                fenceChar = '`';
                fenceLen = attachedOpenMatch[2].length;
                codeLang = attachedOpenMatch[3].toLowerCase();
                continue;
            }

            out.push(line);
            continue;
        }

        const q = escapeRe(fenceChar);
        const closeExact = new RegExp(`^[ ]{0,3}${q}{${fenceLen},}[ \\t]*$`);
        if (closeExact.test(line)) {
            out.push(line);
            inCode = false;
            fenceChar = '';
            fenceLen = 0;
            codeLang = '';
            continue;
        }

        const closeAtEnd = new RegExp(`^(.*\\S)[ \\t]*(${q}{${fenceLen},})[ \\t]*$`);
        const endMatch = line.match(closeAtEnd);
        if (endMatch) {
            out.push(endMatch[1]);
            out.push(endMatch[2]);
            inCode = false;
            fenceChar = '';
            fenceLen = 0;
            codeLang = '';
            continue;
        }

        if (codeLang !== 'markdown' && codeLang !== 'md') {
            const closeAtStart = new RegExp(`^[ ]{0,3}(${q}{${fenceLen},})([ \\t]*\\S.*)$`);
            const startMatch = line.match(closeAtStart);
            const hasMoreFence = new RegExp(`${q}{${fenceLen},}`);
            if (startMatch && !hasMoreFence.test(startMatch[2])) {
                out.push(startMatch[1]);
                out.push(startMatch[2].trimStart());
                inCode = false;
                fenceChar = '';
                fenceLen = 0;
                codeLang = '';
                continue;
            }
        }

        out.push(line);
    }

    return out.join('\n');
}

function sanitizeModelText(text) {
    if (!text) return '';
    const cleaned = String(text)
        .replace(/\r\n/g, '\n')
        .replace(/([ \t])\uFFFD+[\uFE0F\u200D]*[ \t]+/g, '$1')
        .replace(/(^|\n)\uFFFD+[\uFE0F\u200D]*[ \t]*/g, '$1')
        .replace(/\uFFFD+[\uFE0F\u200D]*/g, '')
        .replace(/(^|[\s#*\->])\uFE0F+/gm, '$1');
    return normalizeMarkdownFences(cleaned);
}

function renderMarkdown(text) {
    return DOMPurify.sanitize(marked.parse(sanitizeModelText(text || '')));
}

function isNearBottom(el, threshold = 140) {
    if (!el) return true;
    return (el.scrollHeight - el.scrollTop - el.clientHeight) < threshold;
}

function autoResize(textarea) {
    textarea.style.height = 'auto';
    textarea.style.height = textarea.scrollHeight + 'px';
}

async function createNewChat() {
    const res = await fetch('api.php?action=new_conversation');
    const data = await res.json();
    currentConversationId = data.id;
    revokeActiveMessageObjectUrls();
    clearPendingAttachments(true);
    document.getElementById('chat-messages').innerHTML = '';
    loadHistory();
}

async function loadHistory() {
    const res = await fetch('api.php?action=list_conversations');
    const data = await res.json();
    const list = document.getElementById('history-list');
    list.innerHTML = '';
    data.forEach(chat => {
        const item = document.createElement('div');
        item.className = `history-item ${chat.id == currentConversationId ? 'active' : ''}`;
        item.onclick = () => selectChat(chat.id);

        const titleSpan = document.createElement('span');
        titleSpan.className = 'history-title';
        titleSpan.innerText = chat.title || 'Nova Conversa';
        titleSpan.title = chat.title || 'Nova Conversa';
        item.appendChild(titleSpan);

        const actionsDiv = document.createElement('div');
        actionsDiv.className = 'history-actions';

        const renameBtn = document.createElement('button');
        renameBtn.type = 'button';
        renameBtn.className = 'history-action-btn rename';
        renameBtn.title = 'Renomear conversa';
        renameBtn.innerHTML = '<i class="fa-solid fa-pen"></i>';
        renameBtn.onclick = (e) => {
            e.stopPropagation();
            startRenameChat(chat.id, chat.title || 'Nova Conversa', item, titleSpan);
        };

        const deleteBtn = document.createElement('button');
        deleteBtn.type = 'button';
        deleteBtn.className = 'history-action-btn delete';
        deleteBtn.title = 'Excluir conversa';
        deleteBtn.innerHTML = '<i class="fa-solid fa-trash"></i>';
        deleteBtn.onclick = (e) => {
            e.stopPropagation();
            deleteChat(chat.id, chat.title || 'Nova Conversa');
        };

        actionsDiv.appendChild(renameBtn);
        actionsDiv.appendChild(deleteBtn);
        item.appendChild(actionsDiv);

        list.appendChild(item);
    });
}

function startRenameChat(chatId, currentTitle, itemEl, titleSpan) {
    if (itemEl.querySelector('.history-rename-input')) return;

    const input = document.createElement('input');
    input.type = 'text';
    input.className = 'history-rename-input';
    input.value = currentTitle;

    const actionsDiv = itemEl.querySelector('.history-actions');
    if (actionsDiv) actionsDiv.style.display = 'none';
    titleSpan.style.display = 'none';

    itemEl.insertBefore(input, titleSpan);
    input.focus();
    input.select();

    let finished = false;
    const finishRename = async (save) => {
        if (finished) return;
        finished = true;
        const newTitle = input.value.trim();
        if (save && newTitle && newTitle !== currentTitle) {
            try {
                await fetch('api.php?action=rename_conversation', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: `conversation_id=${encodeURIComponent(chatId)}&title=${encodeURIComponent(newTitle)}`
                });
            } catch (err) {
                console.error('Erro ao renomear conversa:', err);
            }
        }
        loadHistory();
    };

    input.onclick = (e) => e.stopPropagation();
    input.onkeydown = (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            finishRename(true);
        } else if (e.key === 'Escape') {
            e.preventDefault();
            finishRename(false);
        }
    };
    input.onblur = () => finishRename(true);
}

async function deleteChat(chatId, title) {
    if (!confirm(`Deseja realmente excluir a conversa "${title}"?`)) return;
    try {
        await fetch('api.php?action=delete_conversation', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: `conversation_id=${encodeURIComponent(chatId)}`
        });

        if (currentConversationId == chatId) {
            const res = await fetch('api.php?action=list_conversations');
            const remaining = await res.json();
            if (remaining.length > 0) {
                await selectChat(remaining[0].id);
            } else {
                await createNewChat();
            }
        } else {
            loadHistory();
        }
    } catch (err) {
        console.error('Erro ao excluir conversa:', err);
    }
}

async function selectChat(id) {
    currentConversationId = id;
    revokeActiveMessageObjectUrls();
    loadHistory();
    const res = await fetch(`api.php?action=get_messages&conversation_id=${id}`);
    const messages = await res.json();
    const chatBox = document.getElementById('chat-messages');
    chatBox.innerHTML = '';
    messages.forEach(msg => {
        let metricsObj = null;
        if (msg.metrics) {
            try {
                metricsObj = JSON.parse(msg.metrics);
            } catch (e) {
                metricsObj = null;
            }
        }
        addMessage(msg.role, msg.content, false, metricsObj, msg.attachments || []);
    });
    chatBox.scrollTop = chatBox.scrollHeight;
}

function parseThoughtAndContent(rawText) {
    if (!rawText) return { thought: '', content: '', hasThought: false, isOpen: false };
    
    // 1. Suporte para tags completas <think>...</think>
    const thinkRegex = /<think>([\s\S]*?)<\/think>/i;
    const match = rawText.match(thinkRegex);
    if (match) {
        const thought = match[1].trim();
        const content = rawText.replace(thinkRegex, '').trim();
        return { thought, content, hasThought: true, isOpen: false };
    }

    // 2. Suporte para quando o servidor já incluiu <think> no template de prompt e emite apenas ...</think>
    if (!/<think>/i.test(rawText) && /<\/think>/i.test(rawText)) {
        const closeIdx = rawText.search(/<\/think>/i);
        const thought = rawText.slice(0, closeIdx).trim();
        const content = rawText.slice(closeIdx).replace(/^<\/think>/i, '').trim();
        return { thought, content, hasThought: true, isOpen: false };
    }
    
    // 3. Suporte para tag <think> ainda aberta durante o streaming
    const openThinkRegex = /<think>([\s\S]*)$/i;
    const openMatch = rawText.match(openThinkRegex);
    if (openMatch) {
        const thought = openMatch[1].trim();
        const content = rawText.replace(openThinkRegex, '').trim();
        return { thought, content, hasThought: true, isOpen: true };
    }
    
    return { thought: '', content: rawText, hasThought: false, isOpen: false };
}

function toggleThought(headerEl) {
    const container = headerEl.closest('.thought-container');
    if (!container) return;
    container.classList.toggle('is-collapsed');
}

function enhanceMarkdownContent(container) {
    if (!container) return;

    // 1. Destaque de sintaxe e botão de copiar em blocos de código
    container.querySelectorAll('pre').forEach((pre) => {
        const code = pre.querySelector('code');
        if (code && !pre.parentElement.classList.contains('code-wrapper')) {
            if (typeof hljs !== 'undefined') {
                hljs.highlightElement(code);
            }

            let lang = 'código';
            code.classList.forEach(cls => {
                if (cls.startsWith('language-')) {
                    lang = cls.replace('language-', '');
                }
            });

            const wrapper = document.createElement('div');
            wrapper.className = 'code-wrapper';

            const header = document.createElement('div');
            header.className = 'code-header';

            const langLabel = document.createElement('span');
            langLabel.className = 'code-lang';
            langLabel.innerText = lang;

            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'copy-btn';
            btn.innerHTML = '<i class="fa-regular fa-copy"></i> Copiar código';
            btn.onclick = () => copyToClipboard(code.innerText, btn);

            header.appendChild(langLabel);
            header.appendChild(btn);

            pre.parentNode.insertBefore(wrapper, pre);
            wrapper.appendChild(header);
            wrapper.appendChild(pre);
        }
    });

    // 2. Envolve tabelas em container com rolagem horizontal
    container.querySelectorAll('table').forEach((table) => {
        if (!table.parentElement || !table.parentElement.classList.contains('table-wrapper')) {
            const wrapper = document.createElement('div');
            wrapper.className = 'table-wrapper';
            table.parentNode.insertBefore(wrapper, table);
            wrapper.appendChild(table);
        }
    });

    // 3. Links abrem em nova aba com proteção
    container.querySelectorAll('a').forEach((link) => {
        link.setAttribute('target', '_blank');
        link.setAttribute('rel', 'noopener noreferrer');
    });
}

function applyCodeBlockFeatures(container) {
    enhanceMarkdownContent(container);
}

function renderTruncationNoticeHtml(metrics) {
    if (!metrics) return '';
    let m = metrics;
    if (typeof m === 'string') {
        try { m = JSON.parse(m); } catch (e) { return ''; }
    }
    if (!m) return '';
    if (m.finish_reason === 'length') {
        return `
        <div class="truncation-notice">
            <span class="truncation-text"><i class="fa-solid fa-triangle-exclamation"></i> Resposta interrompida pelo limite de tokens do modelo.</span>
            <button type="button" class="continue-response-btn" onclick="continueTruncatedResponse()">Continuar resposta</button>
        </div>`;
    }
    if (m.finish_reason === 'repetition_loop') {
        return `
        <div class="truncation-notice">
            <span class="truncation-text"><i class="fa-solid fa-triangle-exclamation"></i> Resposta interrompida pelo servidor por detecção de repetição em loop.</span>
        </div>`;
    }
    return '';
}

function continueTruncatedResponse() {
    if (currentAbortController) return;
    const input = document.getElementById('msg-input');
    if (!input) return;
    input.value = 'Continue exatamente de onde parou, mantendo a mesma formatação e sem repetir o que já foi escrito.';
    enviar();
}

function renderMetricsHtml(metrics, isLive = false, liveData = null) {
    if (isLive) {
        const speed = liveData && liveData.tokPerSec ? liveData.tokPerSec : '0.0';
        const time = liveData && liveData.elapsedSec ? liveData.elapsedSec : '0.0';
        const tokens = liveData && liveData.tokens ? liveData.tokens : 0;
        return `
            <div class="message-metrics-container">
                <div class="message-metrics is-live">
                    <span class="metric-live-dot" title="Gerando em tempo real"></span>
                    <span class="metric-item speed">
                        ⚡ <span class="metric-val">${speed}</span> <span class="metric-label">tok/s</span>
                    </span>
                    <span class="metric-divider">•</span>
                    <span class="metric-item time">
                        ⏱️ <span class="metric-val">${time}</span><span class="metric-label">s</span>
                    </span>
                    <span class="metric-divider">•</span>
                    <span class="metric-item tokens">
                        📊 <span class="metric-val">${tokens}</span> <span class="metric-label">tokens</span>
                    </span>
                </div>
            </div>`;
    }

    const copyBtnHtml = `
        <button type="button" class="copy-response-btn" onclick="copyMessageResponse(this)" title="Copiar resposta completa">
            <i class="fa-regular fa-copy"></i> <span>Copiar resposta</span>
        </button>`;

    if (!metrics) {
        return `<div class="message-metrics-container">${copyBtnHtml}</div>`;
    }

    let m = metrics;
    if (typeof m === 'string') {
        try { m = JSON.parse(m); } catch (e) { return `<div class="message-metrics-container">${copyBtnHtml}</div>`; }
    }
    if (!m) return `<div class="message-metrics-container">${copyBtnHtml}</div>`;

    const speed = m.tok_per_sec || (m.eval_duration > 0 ? (m.eval_count / (m.eval_duration / 1e9)).toFixed(1) : '0.0');
    const time = m.total_sec || (m.total_duration ? (m.total_duration / 1e9).toFixed(1) : '0.0');
    const tokens = m.eval_count || 0;
    
    const promptTokens = m.prompt_eval_count || 0;

    let tooltipRows = `
        <div class="tooltip-row"><span>Velocidade de geração:</span> <span>${speed} tok/s</span></div>
        <div class="tooltip-row"><span>Tempo decorrido:</span> <span>${time}s</span></div>
        <div class="tooltip-row"><span>Tokens de resposta:</span> <span>${tokens} tokens</span></div>
    `;
    if (promptTokens > 0) {
        tooltipRows += `<div class="tooltip-row"><span>Tokens de prompt:</span> <span>${promptTokens} tokens</span></div>`;
    }
    if (m.cached_tokens > 0) {
        tooltipRows += `<div class="tooltip-row"><span>Tokens em cache (prefix):</span> <span>${m.cached_tokens} tokens</span></div>`;
    }
    if (m.kv_used != null && m.kv_cap > 0) {
        const pct = Math.round((m.kv_used / m.kv_cap) * 100);
        tooltipRows += `<div class="tooltip-row"><span>Contexto (KV):</span> <span>${m.kv_used} / ${m.kv_cap} (${pct}%)</span></div>`;
    }
    if (m.resume) {
        tooltipRows += `<div class="tooltip-row"><span>Cache de sessão:</span> <span>${escapeHtml(String(m.resume))}</span></div>`;
    }

    return `
        <div class="message-metrics-container">
            <div class="message-metrics">
                <span class="metric-item speed" title="Velocidade de geração">
                    ⚡ <span class="metric-val">${speed}</span> <span class="metric-label">tok/s</span>
                </span>
                <span class="metric-divider">•</span>
                <span class="metric-item time" title="Tempo total">
                    ⏱️ <span class="metric-val">${time}</span><span class="metric-label">s</span>
                </span>
                <span class="metric-divider">•</span>
                <span class="metric-item tokens" title="Total de tokens gerados">
                    📊 <span class="metric-val">${tokens}</span> <span class="metric-label">tokens</span>
                </span>
                <div class="metrics-tooltip">
                    <div class="tooltip-title"><i class="fa-solid fa-gauge-high"></i> Desempenho do Modelo</div>
                    ${tooltipRows}
                </div>
            </div>
            ${copyBtnHtml}
        </div>`;
}

function copyMessageResponse(btn) {
    const msgDiv = btn.closest('.message');
    if (!msgDiv) return;
    const rawText = msgDiv.dataset.rawContent || (msgDiv.querySelector('.bubble') ? msgDiv.querySelector('.bubble').innerText : '');
    copyToClipboard(rawText.trim(), btn);
}

function addMessage(role, content, isStreaming = false, metrics = null, attachments = []) {
    const chatBox = document.getElementById('chat-messages');
    let msgDiv;

    if (isStreaming) {
        msgDiv = document.getElementById('streaming-ai-msg');
    }

    if (!msgDiv) {
        msgDiv = document.createElement('div');
        msgDiv.className = `message ${role}`;
        if (isStreaming) msgDiv.id = 'streaming-ai-msg';
        chatBox.appendChild(msgDiv);
    }

    if (role === 'user') {
        let bubble = msgDiv.querySelector('.bubble');
        if (!bubble) {
            bubble = document.createElement('div');
            bubble.className = 'bubble';
            msgDiv.appendChild(bubble);
        }
        bubble.innerHTML = '';

        const hasText = typeof content === 'string' && content.trim() !== '';
        if (Array.isArray(attachments) && attachments.length > 0) {
            const attWrap = document.createElement('div');
            attWrap.className = hasText ? 'message-attachments' : 'message-attachments no-text';

            attachments.forEach(att => {
                const name = att.original_name || att.name || 'anexo';
                const size = att.file_size !== undefined ? att.file_size : (att.size || 0);
                const mime = att.mime_type || att.mimeType || '';
                const type = att.attachment_type || att.type || '';
                const url = att.url || att.objectUrl || '';

                if (type === 'image' && url) {
                    const img = document.createElement('img');
                    img.className = 'msg-attachment-image';
                    img.src = url;
                    img.alt = name;
                    img.title = `${name} (${formatFileSize(size)})`;
                    img.loading = 'lazy';
                    img.onclick = () => openImageLightbox(url, name);
                    attWrap.appendChild(img);
                } else {
                    const el = url ? document.createElement('a') : document.createElement('div');
                    el.className = 'msg-attachment-file';
                    if (url) {
                        el.href = url.includes('api.php?') ? `${url}&download=1` : url;
                        el.download = name;
                        el.target = '_blank';
                        el.rel = 'noopener';
                    }
                    el.title = `${name} (${formatFileSize(size)})`;

                    const icon = document.createElement('i');
                    icon.className = `${getFileIconClass(name, mime)} att-type-icon`;
                    el.appendChild(icon);

                    const info = document.createElement('div');
                    info.className = 'msg-attachment-file-info';

                    const nameSpan = document.createElement('span');
                    nameSpan.className = 'msg-attachment-file-name';
                    nameSpan.textContent = name;

                    const sizeSpan = document.createElement('span');
                    sizeSpan.className = 'msg-attachment-file-size';
                    sizeSpan.textContent = formatFileSize(size);

                    info.appendChild(nameSpan);
                    info.appendChild(sizeSpan);
                    el.appendChild(info);

                    if (url && url.includes('api.php?')) {
                        const dlIcon = document.createElement('i');
                        dlIcon.className = 'fa-solid fa-download msg-attachment-download-icon';
                        el.appendChild(dlIcon);
                    }

                    attWrap.appendChild(el);
                }
            });

            bubble.appendChild(attWrap);
        }

        if (hasText) {
            const textDiv = document.createElement('div');
            textDiv.className = 'msg-text-content';
            textDiv.textContent = content;
            bubble.appendChild(textDiv);
        }

        chatBox.scrollTop = chatBox.scrollHeight;
        return msgDiv;
    }

    // Role: Assistant
    if (isStreaming) {
        let thoughtContainer = msgDiv.querySelector('.thought-container');
        let bubble = msgDiv.querySelector('.bubble');
        let metricsWrap = msgDiv.querySelector('.message-metrics-wrap');

        if (!thoughtContainer) {
            thoughtContainer = document.createElement('div');
            thoughtContainer.className = 'thought-container is-collapsed';
            thoughtContainer.style.display = 'none';
            thoughtContainer.innerHTML = `
                <div class="thought-header" onclick="toggleThought(this)">
                    <div class="thought-header-left">
                        <i class="fa-solid fa-brain thought-icon"></i>
                        <span class="thought-status">Pensando...</span>
                        <span class="thought-timer" style="display:none;">0.0s</span>
                    </div>
                    <i class="fa-solid fa-chevron-down thought-chevron"></i>
                </div>
                <div class="thought-body">
                    <div class="thought-content"></div>
                </div>`;
            msgDiv.appendChild(thoughtContainer);
        }

        if (!bubble) {
            bubble = document.createElement('div');
            bubble.className = 'bubble';
            bubble.innerHTML = `
                <div class="typing-indicator">
                    <div class="typing-dot"></div>
                    <div class="typing-dot"></div>
                    <div class="typing-dot"></div>
                </div>`;
            msgDiv.appendChild(bubble);
        }

        if (!metricsWrap) {
            metricsWrap = document.createElement('div');
            metricsWrap.className = 'message-metrics-wrap';
            metricsWrap.innerHTML = renderMetricsHtml(null, true, { tokPerSec: '0.0', elapsedSec: '0.0', tokens: 0 });
            msgDiv.appendChild(metricsWrap);
        }

        chatBox.scrollTop = chatBox.scrollHeight;
        return msgDiv;
    }

    // Mensagem não streaming (histórico)
    msgDiv.innerHTML = '';
    
    const parsed = parseThoughtAndContent(content);
    const cleanedMainContent = sanitizeModelText(parsed.content || (parsed.hasThought ? '' : content));
    msgDiv.dataset.rawContent = cleanedMainContent;

    if (parsed.hasThought && parsed.thought) {
        const thoughtContainer = document.createElement('div');
        thoughtContainer.className = 'thought-container is-collapsed';
        thoughtContainer.innerHTML = `
            <div class="thought-header" onclick="toggleThought(this)">
                <div class="thought-header-left">
                    <i class="fa-solid fa-brain thought-icon"></i>
                    <span class="thought-status">Processo de raciocínio</span>
                </div>
                <i class="fa-solid fa-chevron-down thought-chevron"></i>
            </div>
            <div class="thought-body">
                <div class="thought-content">${renderMarkdown(parsed.thought)}</div>
            </div>`;
        msgDiv.appendChild(thoughtContainer);
        enhanceMarkdownContent(thoughtContainer.querySelector('.thought-content'));
    }

    const bubble = document.createElement('div');
    bubble.className = 'bubble';
    bubble.innerHTML = renderMarkdown(cleanedMainContent);
    msgDiv.appendChild(bubble);

    enhanceMarkdownContent(bubble);

    const truncationHtml = renderTruncationNoticeHtml(metrics);
    if (truncationHtml) {
        const truncWrap = document.createElement('div');
        truncWrap.className = 'truncation-notice-wrap';
        truncWrap.innerHTML = truncationHtml;
        msgDiv.appendChild(truncWrap);
    }

    const metricsWrap = document.createElement('div');
    metricsWrap.className = 'message-metrics-wrap';
    metricsWrap.innerHTML = renderMetricsHtml(metrics);
    msgDiv.appendChild(metricsWrap);

    chatBox.scrollTop = chatBox.scrollHeight;
    return msgDiv;
}

async function copyToClipboard(text, btn) {
    try {
        if (navigator.clipboard && window.isSecureContext) {
            await navigator.clipboard.writeText(text);
        } else {
            const ta = document.createElement('textarea');
            ta.value = text;
            ta.style.position = 'fixed';
            ta.style.opacity = '0';
            document.body.appendChild(ta);
            ta.focus();
            ta.select();
            document.execCommand('copy');
            document.body.removeChild(ta);
        }
        const originalHTML = btn.innerHTML;
        btn.innerHTML = '<i class="fa-solid fa-check"></i> Copiado!';
        btn.classList.add('copied');
        setTimeout(() => {
            btn.innerHTML = originalHTML;
            btn.classList.remove('copied');
        }, 2000);
    } catch (err) {
        console.error('Falha ao copiar:', err);
    }
}

function finalizeChat() {
    const sendBtn = document.getElementById('send-btn');
    sendBtn.classList.remove('stop-btn');
    sendBtn.innerHTML = SEND_ICON;
    sendBtn.onclick = enviar;
    sendBtn.disabled = false;
    currentAbortController = null;
    loadHistory();
}

function stopResponse() {
    if (currentAbortController) {
        currentAbortController.abort();
    }
    finalizeChat();
}

async function enviar() {
    const input = document.getElementById('msg-input');
    const msg = input.value.trim();
    if (!msg && pendingAttachments.length === 0) return;

    if (!currentConversationId) {
        await createNewChat();
        if (!currentConversationId) {
            alert("Não foi possível criar uma conversa no banco de dados.");
            return;
        }
    }

    const attachmentsToSend = [...pendingAttachments];
    const localAttachments = attachmentsToSend.map(item => {
        if (item.objectUrl) {
            activeMessageObjectUrls.push(item.objectUrl);
        }
        return {
            original_name: item.name,
            mime_type: item.mimeType,
            file_size: item.size,
            attachment_type: item.type,
            url: item.objectUrl || ''
        };
    });

    input.value = '';
    input.style.height = 'auto';
    clearPendingAttachments(false);
    addMessage('user', msg, false, null, localAttachments);

    const sendBtn = document.getElementById('send-btn');
    
    sendBtn.classList.add('stop-btn');
    sendBtn.innerHTML = STOP_ICON;
    sendBtn.onclick = null;
    setTimeout(() => {
        if (currentAbortController) {
            sendBtn.onclick = stopResponse;
        }
    }, 400);

    const abortController = new AbortController();
    currentAbortController = abortController;

    let fullAiThinking = "";
    let fullAiContent = "";
    let renderTargetContent = "";
    let displayedContent = "";
    let inEmbeddedThink = false;
    let isThinking = false;
    let hasThought = false;
    let thinkingStartTime = null;
    let streamStartTime = performance.now();
    let firstTokenTime = null;
    let streamTokens = 0;
    let finalOpenAiMetrics = null;
    let finalOllamaMetrics = null;
    let finalFinishReason = null;

    let aiMsgDiv = addMessage('assistant', "", true);
    let isStreamActive = true;
    let timeoutReached = false;

    // Renderizador fluido sincronizado com a velocidade dos tokens (sem cortar surrogate pairs UTF-16)
    const typewriterInterval = setInterval(() => {
        if (!isStreamActive && displayedContent.length >= renderTargetContent.length) {
            clearInterval(typewriterInterval);
            return;
        }
        if (displayedContent.length < renderTargetContent.length) {
            const diff = renderTargetContent.length - displayedContent.length;
            const step = diff > 60 ? Math.ceil(diff / 3) : (diff > 15 ? Math.ceil(diff / 4) : (diff > 4 ? 2 : 1));
            let nextLen = Math.min(renderTargetContent.length, displayedContent.length + step);
            if (nextLen < renderTargetContent.length) {
                const code = renderTargetContent.charCodeAt(nextLen - 1);
                if (code >= 0xD800 && code <= 0xDBFF) {
                    nextLen++;
                }
            }
            displayedContent = renderTargetContent.slice(0, nextLen);

            const chatBox = document.getElementById('chat-messages');
            const shouldScroll = isNearBottom(chatBox);
            const bubble = aiMsgDiv.querySelector('.bubble');
            if (bubble) {
                bubble.innerHTML = renderMarkdown(displayedContent);
                enhanceMarkdownContent(bubble);
            }
            if (chatBox && shouldScroll) chatBox.scrollTop = chatBox.scrollHeight;
        }
    }, 24);

    const liveStatsInterval = setInterval(() => {
        if (!isStreamActive) {
            clearInterval(liveStatsInterval);
            return;
        }
        const now = performance.now();
        const elapsedSec = ((now - streamStartTime) / 1000).toFixed(1);
        
        let tokPerSec = "0.0";
        if (firstTokenTime) {
            const genDuration = (now - firstTokenTime) / 1000;
            if (genDuration > 0.05 && streamTokens > 0) {
                tokPerSec = (streamTokens / genDuration).toFixed(1);
            }
        }

        const metricsWrap = aiMsgDiv.querySelector('.message-metrics-wrap');
        if (metricsWrap) {
            metricsWrap.innerHTML = renderMetricsHtml(null, true, {
                tokPerSec: tokPerSec,
                elapsedSec: elapsedSec,
                tokens: streamTokens
            });
        }

        if (isThinking && thinkingStartTime) {
            const thoughtEl = aiMsgDiv.querySelector('.thought-container');
            const timerEl = thoughtEl ? thoughtEl.querySelector('.thought-timer') : null;
            if (timerEl) {
                const thinkSec = ((now - thinkingStartTime) / 1000).toFixed(1);
                timerEl.innerText = `${thinkSec}s`;
            }
        }
    }, 100);

    let partialLine = "";

    if (abortController.signal.aborted) return;

    try {
        const selectedModel = document.getElementById('model-select').value;
        const shouldThink = isReasoningModel(selectedModel) && reasoningEnabled;

        const formData = new FormData();
        formData.append('prompt', msg);
        formData.append('conversation_id', String(currentConversationId));
        formData.append('model', selectedModel);
        formData.append('think', shouldThink ? '1' : '0');
        if (isPantheonModel(selectedModel)) {
            formData.append('provider', 'pantheon');
            const meta = getModelMeta(selectedModel);
            if (meta && Array.isArray(meta.think_history) && meta.think_history.includes('drop_last')) {
                formData.append('think_history_support', 'drop_last');
            }
        }
        attachmentsToSend.forEach(item => {
            formData.append('attachments[]', item.file, item.name);
        });

        const response = await fetch('chat.php', {
            method: 'POST',
            body: formData,
            signal: abortController.signal
        });

        const respContentType = (response.headers.get('content-type') || '').toLowerCase();
        if (!response.ok || respContentType.includes('application/json')) {
            let errMsg = "Erro na requisição ao servidor";
            try {
                const errJson = await response.json();
                if (errJson && errJson.error) {
                    errMsg = typeof errJson.error === 'object' ? (errJson.error.message || JSON.stringify(errJson.error)) : errJson.error;
                }
            } catch (_) {}
            throw new Error(errMsg);
        }

        const reader = response.body.getReader();
        const decoder = new TextDecoder();

        let timeoutId = setTimeout(() => {
            if (fullAiContent === "" && fullAiThinking === "" && isStreamActive) {
                timeoutReached = true;
                isStreamActive = false;
                clearInterval(liveStatsInterval);
                aiMsgDiv.querySelector('.bubble').innerHTML = "⚠️ O servidor demorou muito para responder. Verifique se a API está acessível.";
                finalizeChat();
            }
        }, 45000);

        try {
            while (true) {
                const { done, value } = await reader.read();
                if (timeoutReached) break;

                clearTimeout(timeoutId);

                const chunk = done ? decoder.decode() : decoder.decode(value, { stream: true });
                const combined = partialLine + chunk;
                const lines = done ? combined.split('\n') : combined.split('\n');
                partialLine = done ? "" : lines.pop();

                for (let line of lines) {
                    line = line.trim();
                    if (!line || line.startsWith(':')) continue;

                    let dataStr = line;
                    if (dataStr.startsWith('data:')) {
                        dataStr = dataStr.slice(5).trim();
                    }
                    if (dataStr === '[DONE]') {
                        continue;
                    }

                    try {
                        const json = JSON.parse(dataStr);
                        if (json.error) {
                            const errMsg = typeof json.error === 'object' ? (json.error.message || JSON.stringify(json.error)) : json.error;
                            aiMsgDiv.querySelector('.bubble').innerHTML = "❌ " + escapeHtml(errMsg);
                            timeoutReached = true;
                            break;
                        }

                        // 1. Processa formato OpenAI / v1 (choices[0].delta)
                        if (json.choices && json.choices.length > 0) {
                            if (json.choices[0].finish_reason) {
                                finalFinishReason = json.choices[0].finish_reason;
                            }
                        }
                        if (json.choices && json.choices.length > 0 && json.choices[0].delta) {
                            const delta = json.choices[0].delta;
                            
                            // A) Raciocínio explícito no delta (DeepSeek-R1 / o1 / o3 / Qwen / Pantheon)
                            const thinkChunk = delta.reasoning_content || delta.reasoning || delta.thought || delta.thinking || '';
                            if (thinkChunk) {
                                if (!firstTokenTime) firstTokenTime = performance.now();
                                if (!isThinking) {
                                    isThinking = true;
                                    hasThought = true;
                                    thinkingStartTime = performance.now();

                                    const thoughtEl = aiMsgDiv.querySelector('.thought-container');
                                    if (thoughtEl) {
                                        thoughtEl.style.display = 'block';
                                        thoughtEl.classList.remove('is-collapsed');
                                        thoughtEl.classList.add('is-thinking');
                                        const timerEl = thoughtEl.querySelector('.thought-timer');
                                        if (timerEl) timerEl.style.display = 'inline-block';
                                        const statusEl = thoughtEl.querySelector('.thought-status');
                                        if (statusEl) statusEl.innerText = 'Pensando...';
                                    }
                                    const bubble = aiMsgDiv.querySelector('.bubble');
                                    if (bubble && bubble.querySelector('.typing-indicator')) {
                                        bubble.innerHTML = '';
                                    }
                                }

                                fullAiThinking += thinkChunk;
                                streamTokens++;

                                const thoughtContent = aiMsgDiv.querySelector('.thought-content');
                                if (thoughtContent) {
                                    thoughtContent.innerHTML = renderMarkdown(fullAiThinking);
                                    const thoughtBody = aiMsgDiv.querySelector('.thought-body');
                                    if (thoughtBody) thoughtBody.scrollTop = thoughtBody.scrollHeight;
                                }
                            }

                            // B) Conteúdo principal da resposta (com suporte a <think>...</think> mesmo fragmentado entre tokens)
                            const contentChunk = delta.content || '';
                            if (contentChunk) {
                                if (!firstTokenTime) firstTokenTime = performance.now();

                                if (isThinking && !inEmbeddedThink) {
                                    isThinking = false;
                                    const thoughtEl = aiMsgDiv.querySelector('.thought-container');
                                    if (thoughtEl) {
                                        thoughtEl.classList.remove('is-thinking');
                                        const dur = ((performance.now() - (thinkingStartTime || streamStartTime)) / 1000).toFixed(1);
                                        const statusEl = thoughtEl.querySelector('.thought-status');
                                        if (statusEl) statusEl.innerText = `Pensou por ${dur}s`;
                                        const timerEl = thoughtEl.querySelector('.thought-timer');
                                        if (timerEl) timerEl.style.display = 'none';
                                    }
                                }

                                if (contentChunk.includes('<think>') || contentChunk.includes('</think>') || inEmbeddedThink) {
                                    let processChunk = contentChunk;
                                    if (processChunk.includes('<think>')) {
                                        inEmbeddedThink = true;
                                        isThinking = true;
                                        hasThought = true;
                                        if (!thinkingStartTime) thinkingStartTime = performance.now();
                                        const thoughtEl = aiMsgDiv.querySelector('.thought-container');
                                        if (thoughtEl) {
                                            thoughtEl.style.display = 'block';
                                            thoughtEl.classList.remove('is-collapsed');
                                            thoughtEl.classList.add('is-thinking');
                                        }
                                        const parts = processChunk.split(/<think>/i);
                                        fullAiContent += parts[0];
                                        processChunk = parts.slice(1).join('');
                                    }
                                    if (processChunk.includes('</think>')) {
                                        const parts = processChunk.split(/<\/think>/i);
                                        if (!inEmbeddedThink && fullAiThinking === '') {
                                            // Caso o servidor tenha aberto <think> no template de prompt e emitido apenas ...</think>
                                            fullAiThinking = (fullAiContent + parts[0]).trim();
                                            fullAiContent = parts.slice(1).join('');
                                            displayedContent = "";
                                        } else {
                                            fullAiThinking += parts[0];
                                            fullAiContent += parts.slice(1).join('');
                                        }
                                        inEmbeddedThink = false;
                                        isThinking = false;
                                        hasThought = true;

                                        const thoughtEl = aiMsgDiv.querySelector('.thought-container');
                                        if (thoughtEl) {
                                            thoughtEl.style.display = 'block';
                                            thoughtEl.classList.remove('is-thinking');
                                            const dur = ((performance.now() - (thinkingStartTime || streamStartTime)) / 1000).toFixed(1);
                                            const statusEl = thoughtEl.querySelector('.thought-status');
                                            if (statusEl) statusEl.innerText = `Pensou por ${dur}s`;
                                        }
                                    } else {
                                        fullAiThinking += processChunk;
                                    }

                                    const thoughtContent = aiMsgDiv.querySelector('.thought-content');
                                    if (thoughtContent) {
                                        thoughtContent.innerHTML = renderMarkdown(fullAiThinking);
                                    }
                                } else {
                                    fullAiContent += contentChunk;
                                }

                                streamTokens++;
                                renderTargetContent = fullAiContent;
                            }
                        }

                        // 2. Processa estatísticas de uso OpenAI
                        if (json.usage) {
                            finalOpenAiMetrics = json.usage;
                        }
                        if (json.finish_reason) {
                            finalFinishReason = json.finish_reason;
                        }

                        // 3. Compatibilidade retroativa com formato Ollama legado
                        if (json.message) {
                            if (json.message.thinking) {
                                if (!firstTokenTime) firstTokenTime = performance.now();
                                if (!isThinking) {
                                    isThinking = true;
                                    hasThought = true;
                                    thinkingStartTime = performance.now();
                                    const thoughtEl = aiMsgDiv.querySelector('.thought-container');
                                    if (thoughtEl) {
                                        thoughtEl.style.display = 'block';
                                        thoughtEl.classList.remove('is-collapsed');
                                        thoughtEl.classList.add('is-thinking');
                                    }
                                }
                                fullAiThinking += json.message.thinking;
                                streamTokens++;
                                const thoughtContent = aiMsgDiv.querySelector('.thought-content');
                                if (thoughtContent) thoughtContent.innerHTML = renderMarkdown(fullAiThinking);
                            }

                            if (json.message.content) {
                                if (!firstTokenTime) firstTokenTime = performance.now();
                                if (isThinking) {
                                    isThinking = false;
                                    const thoughtEl = aiMsgDiv.querySelector('.thought-container');
                                    if (thoughtEl) thoughtEl.classList.remove('is-thinking');
                                }
                                fullAiContent += json.message.content;
                                streamTokens++;
                                renderTargetContent = fullAiContent;
                            }
                        }

                        if (json.done_reason) {
                            finalFinishReason = json.done_reason;
                        }
                        if (json.done) {
                            finalOllamaMetrics = json;
                        }

                    } catch (e) {
                        console.warn("Falha ao processar linha:", line);
                    }
                }

                if (done) break;
            }
        } catch (err) {
            if (err.name === 'AbortError') {
                console.log("Resposta cancelada pelo usuário");
            } else {
                console.error("Stream error:", err);
                if (fullAiContent === "" && fullAiThinking === "") {
                    aiMsgDiv.querySelector('.bubble').innerHTML = "❌ Ocorreu um erro ao ler o stream do servidor.";
                }
            }
        } finally {
            isStreamActive = false;
            clearInterval(liveStatsInterval);
            clearInterval(typewriterInterval);

            if (isThinking) {
                isThinking = false;
                const thoughtEl = aiMsgDiv.querySelector('.thought-container');
                if (thoughtEl) {
                    thoughtEl.classList.remove('is-thinking');
                    const dur = ((performance.now() - (thinkingStartTime || streamStartTime)) / 1000).toFixed(1);
                    const statusEl = thoughtEl.querySelector('.thought-status');
                    if (statusEl) statusEl.innerText = `Pensou por ${dur}s`;
                    const timerEl = thoughtEl.querySelector('.thought-timer');
                    if (timerEl) timerEl.style.display = 'none';
                }
            }

            // Caso tags <think>...</think> tenham vindo fragmentadas entre tokens durante o stream
            if (fullAiContent !== "" && (/<think>/i.test(fullAiContent) || /<\/think>/i.test(fullAiContent))) {
                const parsedFinal = parseThoughtAndContent(fullAiContent);
                if (parsedFinal.hasThought) {
                    if (parsedFinal.thought) {
                        fullAiThinking = fullAiThinking ? (fullAiThinking + "\n" + parsedFinal.thought) : parsedFinal.thought;
                    }
                    fullAiContent = parsedFinal.content;
                    const thoughtEl = aiMsgDiv.querySelector('.thought-container');
                    if (thoughtEl) {
                        thoughtEl.style.display = 'block';
                        thoughtEl.classList.remove('is-thinking');
                        const dur = ((performance.now() - (thinkingStartTime || streamStartTime)) / 1000).toFixed(1);
                        const statusEl = thoughtEl.querySelector('.thought-status');
                        if (statusEl) statusEl.innerText = `Pensou por ${dur}s`;
                    }
                }
            }

            const bubble = aiMsgDiv.querySelector('.bubble');
            if (bubble && fullAiContent !== "") {
                const cleanedFinalContent = sanitizeModelText(fullAiContent);
                aiMsgDiv.dataset.rawContent = cleanedFinalContent;
                bubble.innerHTML = renderMarkdown(cleanedFinalContent);
                enhanceMarkdownContent(bubble);
            } else if (bubble && !timeoutReached && fullAiContent === "" && fullAiThinking === "") {
                if (bubble.querySelector('.typing-indicator') || bubble.innerHTML.trim() === '') {
                    bubble.innerHTML = "⚠️ O servidor encerrou a resposta sem retornar conteúdo.";
                }
            }

            const thoughtContent = aiMsgDiv.querySelector('.thought-content');
            if (thoughtContent && fullAiThinking !== "") {
                thoughtContent.innerHTML = renderMarkdown(fullAiThinking);
                enhanceMarkdownContent(thoughtContent);
            }

            // Consolidação final das métricas
            const now = performance.now();
            let consolidatedMetrics = null;

            if (finalOpenAiMetrics && (finalOpenAiMetrics.completion_tokens || finalOpenAiMetrics.total_tokens)) {
                const evalCount = finalOpenAiMetrics.completion_tokens || streamTokens;
                const promptCount = finalOpenAiMetrics.prompt_tokens || 0;
                const totalDurationSec = ((now - streamStartTime) / 1000).toFixed(1);
                const genDuration = firstTokenTime ? (now - firstTokenTime) / 1000 : parseFloat(totalDurationSec);
                const tokPerSec = (genDuration > 0.05 && evalCount > 0) ? (evalCount / genDuration).toFixed(1) : "0.0";

                consolidatedMetrics = {
                    eval_count: evalCount,
                    prompt_eval_count: promptCount,
                    tok_per_sec: tokPerSec,
                    total_sec: totalDurationSec,
                    finish_reason: finalFinishReason
                };
                if (finalOpenAiMetrics.prompt_tokens_details && typeof finalOpenAiMetrics.prompt_tokens_details.cached_tokens === 'number') {
                    consolidatedMetrics.cached_tokens = finalOpenAiMetrics.prompt_tokens_details.cached_tokens;
                }
                if (typeof finalOpenAiMetrics.kv_used === 'number') {
                    consolidatedMetrics.kv_used = finalOpenAiMetrics.kv_used;
                }
                if (typeof finalOpenAiMetrics.kv_cap === 'number') {
                    consolidatedMetrics.kv_cap = finalOpenAiMetrics.kv_cap;
                }
                if (typeof finalOpenAiMetrics.resume === 'string' && finalOpenAiMetrics.resume !== '') {
                    consolidatedMetrics.resume = finalOpenAiMetrics.resume;
                }
                if (typeof finalOpenAiMetrics.prefill_tokens === 'number') {
                    consolidatedMetrics.prefill_tokens = finalOpenAiMetrics.prefill_tokens;
                }
            } else if (finalOllamaMetrics && finalOllamaMetrics.eval_count) {
                const evalCount = finalOllamaMetrics.eval_count;
                const evalDuration = finalOllamaMetrics.eval_duration || 0;
                const totalDuration = finalOllamaMetrics.total_duration || 0;
                const tokPerSec = (evalDuration > 0) ? (evalCount / (evalDuration / 1e9)).toFixed(1) : "0.0";
                const totalSec = (totalDuration > 0) ? (totalDuration / 1e9).toFixed(1) : ((now - streamStartTime) / 1000).toFixed(1);

                consolidatedMetrics = {
                    eval_count: evalCount,
                    eval_duration: evalDuration,
                    total_duration: totalDuration,
                    tok_per_sec: tokPerSec,
                    total_sec: totalSec,
                    prompt_eval_count: finalOllamaMetrics.prompt_eval_count || 0,
                    prompt_eval_duration: finalOllamaMetrics.prompt_eval_duration || 0,
                    load_duration: finalOllamaMetrics.load_duration || 0,
                    finish_reason: finalFinishReason || finalOllamaMetrics.done_reason || null
                };
            } else {
                const totalDurationSec = ((now - streamStartTime) / 1000).toFixed(1);
                const genDuration = firstTokenTime ? (now - firstTokenTime) / 1000 : parseFloat(totalDurationSec);
                const tokPerSec = (genDuration > 0.05 && streamTokens > 0) ? (streamTokens / genDuration).toFixed(1) : "0.0";

                consolidatedMetrics = {
                    eval_count: streamTokens,
                    tok_per_sec: tokPerSec,
                    total_sec: totalDurationSec,
                    finish_reason: finalFinishReason
                };
            }

            const metricsWrap = aiMsgDiv.querySelector('.message-metrics-wrap');
            const truncationHtml = renderTruncationNoticeHtml(consolidatedMetrics);
            if (truncationHtml && !aiMsgDiv.querySelector('.truncation-notice-wrap')) {
                const truncWrap = document.createElement('div');
                truncWrap.className = 'truncation-notice-wrap';
                truncWrap.innerHTML = truncationHtml;
                if (metricsWrap) {
                    aiMsgDiv.insertBefore(truncWrap, metricsWrap);
                } else {
                    aiMsgDiv.appendChild(truncWrap);
                }
            }
            if (metricsWrap) {
                metricsWrap.innerHTML = renderMetricsHtml(consolidatedMetrics);
            }

            aiMsgDiv.removeAttribute('id');
            finalizeChat();
        }

    } catch (globalErr) {
        isStreamActive = false;
        clearInterval(liveStatsInterval);
        clearInterval(typewriterInterval);
        if (globalErr.name !== 'AbortError') {
            console.error("Global fetch error:", globalErr);
            aiMsgDiv.querySelector('.bubble').innerHTML = "❌ Erro crítico: " + escapeHtml(globalErr.message);
            finalizeChat();
        }
    }
}

let modelLoading = false;

// Modelos carregados na memória (só a API nativa do Ollama informa)
async function fetchRunningModels() {
    if (!IS_OLLAMA) return [];
    try {
        const res = await fetch('api.php?action=list_running_models');
        const data = await res.json();
        return (data.models || []).map(m => m.name).filter(Boolean);
    } catch (e) {
        return [];
    }
}

async function checkServiceStatus() {
    if (modelLoading) return;
    try {
        const res = await fetch('api.php?action=check_status');
        const data = await res.json();
        const dot = document.getElementById('status-dot');
        const text = document.getElementById('status-text');

        let endpointLabel = data.error || (IS_OLLAMA ? 'Ollama' : 'API OpenAI');
        if (data.base_url) {
            try {
                const u = new URL(data.base_url);
                endpointLabel = u.port ? `${u.hostname}:${u.port}` : u.hostname;
            } catch (_) {
                endpointLabel = data.base_url;
            }
        }

        if (data.online) {
            dot.className = 'status-dot online';
            let detail = escapeHtml(endpointLabel);
            if (IS_OLLAMA) {
                const running = await fetchRunningModels();
                detail = running.length > 0
                    ? `Ativo: 🚀 <b>${escapeHtml(running.map(m => m.replace(/:latest$/, '')).join(', '))}</b>`
                    : 'Nenhum modelo ativo';
            }
            if (modelLoading) return; // Não sobrescreve o aviso de carregamento
            text.innerHTML = `Online <span style="font-size: 11px; opacity: 0.8; margin-left: 5px;">• ${detail}</span>`;
            if (installedModelsGlobal.length === 0) {
                fetchModels();
            }
        } else {
            dot.className = 'status-dot offline';
            text.innerHTML = `Offline <span style="font-size: 11px; opacity: 0.8; margin-left: 5px;">• ${escapeHtml(endpointLabel)}</span>`;
        }
    } catch (e) {
        const dot = document.getElementById('status-dot');
        const text = document.getElementById('status-text');
        if (dot) dot.className = 'status-dot offline';
        if (text) text.innerText = 'Erro de Conexão';
    }
}

async function fetchModels() {
    if (IS_OLLAMA) return fetchOllamaModels();
    try {
        const res = await fetch('api.php?action=list_models');
        const data = await res.json();
        const select = document.getElementById('model-select');
        
        const modelsList = data.data || data.models || [];
        serverModelsMeta = {};
        modelsList.forEach(m => {
            if (m && typeof m === 'object') {
                const id = m.id || m.name;
                if (id) {
                    serverModelsMeta[id] = m;
                    serverModelsMeta[id.toLowerCase().trim()] = m;
                }
            }
        });
        const availableModelIds = modelsList.map(m => m.id || m.name || m);
        installedModelsGlobal = availableModelIds;
        
        select.innerHTML = '';

        // 1. Modelos detectados na API configurada (/v1/models)
        if (availableModelIds.length > 0) {
            const serverGroup = document.createElement('optgroup');
            serverGroup.label = "Modelos Disponíveis na API (/v1/models)";
            availableModelIds.forEach(m => {
                const opt = document.createElement('option');
                opt.value = m;
                const isReasoning = isReasoningModel(m);
                opt.innerText = m + (isReasoning ? ' 🧠 (Raciocínio)' : '');
                serverGroup.appendChild(opt);
            });
            select.appendChild(serverGroup);
        }

        // 2. Modelos Padrão / Compatíveis
        const targetGroup = document.createElement('optgroup');
        targetGroup.label = "Outros Modelos Sugeridos";
        TARGET_MODELS.forEach(target => {
            if (!availableModelIds.includes(target.id)) {
                const opt = document.createElement('option');
                opt.value = target.id;
                opt.innerText = target.name + (target.reasoning ? ' 🧠' : '');
                targetGroup.appendChild(opt);
            }
        });
        select.appendChild(targetGroup);

        // Prioriza modelos reais retornados pelo servidor (/v1/models)
        const lastModel = localStorage.getItem(SELECTED_MODEL_KEY);
        if (availableModelIds.length > 0) {
            if (lastModel && availableModelIds.includes(lastModel)) {
                select.value = lastModel;
            } else {
                select.value = availableModelIds[0];
                localStorage.setItem(SELECTED_MODEL_KEY, availableModelIds[0]);
            }
        } else if (lastModel && Array.from(select.options).some(o => o.value === lastModel)) {
            select.value = lastModel;
        } else {
            select.value = TARGET_MODELS[0].id;
        }
        updateReasoningUI();
    } catch (e) {
        console.error("Erro ao buscar modelos:", e);
        document.getElementById('model-select').innerHTML = '<option value="default">Padrão (API)</option>';
        updateReasoningUI();
    }
}

// Lista do modo Ollama: instalados (com indicação do que está na memória) e sugestões a instalar
async function fetchOllamaModels() {
    const select = document.getElementById('model-select');
    try {
        const [res, running] = await Promise.all([fetch('api.php?action=list_models'), fetchRunningModels()]);
        const installed = (await res.json()).data || [];

        serverModelsMeta = {};
        installed.forEach(m => {
            serverModelsMeta[m.id] = m;
            serverModelsMeta[m.id.toLowerCase().trim()] = m;
        });
        const installedIds = installed.map(m => m.id);
        installedModelsGlobal = installedIds;

        const findInstalled = (name) => name && installedIds.find(m => normalizeModelName(m) === normalizeModelName(name));
        const isRunning = (name) => running.some(m => normalizeModelName(m) === normalizeModelName(name));

        select.innerHTML = '';

        if (installedIds.length > 0) {
            const group = document.createElement('optgroup');
            group.label = `Modelos Instalados no Ollama (${installedIds.length})`;
            installedIds.forEach(id => {
                const target = TARGET_MODELS.find(t => normalizeModelName(t.id) === normalizeModelName(id));
                const label = (target ? `${target.name} [${id}]` : id) + (isReasoningModel(id) ? ' 🧠' : '');
                const opt = document.createElement('option');
                opt.value = id;
                if (isRunning(id)) {
                    opt.innerText = `${label} 🚀 (Rodando / VRAM)`;
                    opt.style.fontWeight = 'bold';
                    opt.style.color = '#3fb950';
                } else {
                    opt.innerText = `${label} ✅ (Instalado)`;
                }
                group.appendChild(opt);
            });
            select.appendChild(group);
        }

        const suggested = TARGET_MODELS.filter(t => !findInstalled(t.id));
        if (suggested.length > 0) {
            const group = document.createElement('optgroup');
            group.label = installedIds.length > 0 ? 'Modelos Sugeridos (Pull necessário)' : 'Modelos Sugeridos (Nenhum modelo detectado no Ollama)';
            suggested.forEach(target => {
                const opt = document.createElement('option');
                opt.value = target.id;
                opt.innerText = `${target.name} ⏳ (Pull necessário)`;
                opt.style.color = '#888';
                group.appendChild(opt);
            });
            select.appendChild(group);
        }

        // Prioridade: último escolhido (se instalado), modelo já na memória, primeiro instalado que não seja de embedding
        const isChatModel = (m) => !m.toLowerCase().includes('embed');
        const preferred = findInstalled(localStorage.getItem(SELECTED_MODEL_KEY))
            || findInstalled(running.find(isChatModel))
            || installedIds.find(isChatModel)
            || installedIds[0];
        if (preferred) select.value = preferred;
    } catch (e) {
        console.error("Erro ao buscar modelos:", e);
        select.innerHTML = '<option value="">Erro ao carregar modelos</option>';
    }
    updateReasoningUI();
}

// Carrega o modelo escolhido na memória do Ollama (e descarrega os demais)
async function activateOllamaModel(select) {
    const selectedModel = select.value;
    const restorePrevious = async () => {
        const last = localStorage.getItem(SELECTED_MODEL_KEY);
        if (last && Array.from(select.options).some(o => o.value === last)) {
            select.value = last;
        } else {
            await fetchModels();
        }
        updateReasoningUI();
    };

    const isInstalled = installedModelsGlobal.some(m => normalizeModelName(m) === normalizeModelName(selectedModel));
    if (!isInstalled) {
        alert(`⚠️ O modelo "${selectedModel}" precisa ser instalado primeiro.\nExecute no terminal: ollama pull ${selectedModel}`);
        await restorePrevious();
        return;
    }

    const sendBtn = document.getElementById('send-btn');
    const msgInput = document.getElementById('msg-input');
    const statusText = document.getElementById('status-text');

    modelLoading = true;
    select.disabled = true;
    sendBtn.disabled = true;
    msgInput.disabled = true;
    statusText.innerHTML = `<span style="color: #fbbf24;"><i class="fa-solid fa-spinner fa-spin" style="margin-right: 5px;"></i> Inicializando <b>${escapeHtml(selectedModel)}</b>...</span>`;

    try {
        const formData = new FormData();
        formData.append('model', selectedModel);
        const res = await fetch('api.php?action=run_model', { method: 'POST', body: formData });
        const result = await res.json();
        if (!result.success) throw new Error(result.error || 'Erro desconhecido ao carregar modelo');
        localStorage.setItem(SELECTED_MODEL_KEY, selectedModel);
        await fetchModels();
    } catch (err) {
        console.error("Erro ao ativar modelo:", err);
        alert(`❌ Falha ao carregar o modelo "${selectedModel}": ${err.message}`);
        await restorePrevious();
    } finally {
        modelLoading = false;
        select.disabled = false;
        sendBtn.disabled = false;
        msgInput.disabled = false;
        checkServiceStatus();
    }
}

// Salva a seleção do modelo e atualiza os controles
document.getElementById('model-select').addEventListener('change', (e) => {
    updateReasoningUI();
    if (IS_OLLAMA) {
        activateOllamaModel(e.target);
    } else {
        localStorage.setItem(SELECTED_MODEL_KEY, e.target.value);
    }
});

// Inicialização
(async () => {
    updateReasoningUI();
    checkServiceStatus();
    await fetchModels();
    setInterval(checkServiceStatus, 8000);

    const res = await fetch('api.php?action=list_conversations');
    const data = await res.json();
    if (data.length > 0) {
        selectChat(data[0].id);
    } else {
        createNewChat();
    }
})();

document.getElementById('msg-input').addEventListener('keydown', (e) => {
    if (e.key === 'Enter' && !e.shiftKey) {
        e.preventDefault();
        enviar();
    }
});

// Eventos de anexo: botão de clipe, seleção de arquivo, drag & drop, colar e lightbox
(function setupAttachmentEvents() {
    const attachBtn = document.getElementById('attach-btn');
    const fileInput = document.getElementById('file-input');
    const msgInput = document.getElementById('msg-input');
    const mainChat = document.getElementById('main-chat');
    const dropOverlay = document.getElementById('drop-overlay');
    const lightbox = document.getElementById('image-lightbox');
    const lightboxClose = lightbox ? lightbox.querySelector('.lightbox-close') : null;

    if (attachBtn && fileInput) {
        attachBtn.addEventListener('click', () => fileInput.click());
        fileInput.addEventListener('change', (e) => {
            if (e.target.files && e.target.files.length > 0) {
                addFilesToQueue(e.target.files);
            }
            e.target.value = '';
        });
    }

    if (msgInput) {
        msgInput.addEventListener('paste', (e) => {
            const cd = e.clipboardData;
            if (!cd) return;
            const pastedFiles = [];
            if (cd.files && cd.files.length > 0) {
                for (const f of cd.files) pastedFiles.push(f);
            } else if (cd.items) {
                for (const item of cd.items) {
                    if (item.kind === 'file') {
                        const f = item.getAsFile();
                        if (f) pastedFiles.push(f);
                    }
                }
            }
            if (pastedFiles.length > 0) {
                e.preventDefault();
                addFilesToQueue(pastedFiles);
            }
        });
    }

    if (mainChat && dropOverlay) {
        const hasFiles = (e) => e.dataTransfer && Array.from(e.dataTransfer.types || []).includes('Files');

        mainChat.addEventListener('dragenter', (e) => {
            if (!hasFiles(e)) return;
            e.preventDefault();
            dragDepth++;
            dropOverlay.classList.add('visible');
        });

        mainChat.addEventListener('dragover', (e) => {
            if (!hasFiles(e)) return;
            e.preventDefault();
            e.dataTransfer.dropEffect = 'copy';
        });

        mainChat.addEventListener('dragleave', (e) => {
            if (!hasFiles(e)) return;
            e.preventDefault();
            dragDepth = Math.max(0, dragDepth - 1);
            if (dragDepth === 0) {
                dropOverlay.classList.remove('visible');
            }
        });

        mainChat.addEventListener('drop', (e) => {
            if (!hasFiles(e)) return;
            e.preventDefault();
            dragDepth = 0;
            dropOverlay.classList.remove('visible');
            if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length > 0) {
                addFilesToQueue(e.dataTransfer.files);
            }
        });
    }

    if (lightbox) {
        lightbox.addEventListener('click', (e) => {
            if (e.target === lightbox) closeImageLightbox();
        });
    }
    if (lightboxClose) {
        lightboxClose.addEventListener('click', closeImageLightbox);
    }
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && lightbox && lightbox.style.display !== 'none') {
            closeImageLightbox();
        }
    });
})();
