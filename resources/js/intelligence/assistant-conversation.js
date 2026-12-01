import axios from 'axios';

const REQUEST_TIMEOUT_MS = 30_000;
const states = new WeakMap();

const APPLICATION_ERRORS = {
    disabled: 'المساعد غير متاح حالياً.',
    unavailable: 'تعذر إعداد الإجابة حالياً. يرجى المحاولة لاحقاً.',
    timeout: 'استغرق إعداد الإجابة وقتاً أطول من المتوقع. يرجى المحاولة مجدداً.',
    invalid_output: 'تعذر التحقق من الإجابة. يرجى إعادة صياغة السؤال والمحاولة مجدداً.',
    insufficient_data: 'لا تتوفر بيانات كافية للإجابة عن هذا السؤال.',
    unsupported_input: 'هذا السؤال غير مدعوم حالياً. اسأل عن القراءات أو جدول الدواء أو الجرعات والتذكيرات.',
};

const HTTP_ERRORS = {
    401: 'انتهت جلسة الدخول. أُزيلت المحادثة؛ يرجى تسجيل الدخول مجدداً.',
    403: 'ليس لديك صلاحية الوصول إلى بيانات هذا الملف.',
    422: 'تعذر إرسال السؤال. تأكد من أن السؤال واضح ومكتوب باللغة العربية.',
    429: 'تم إرسال عدة طلبات بسرعة. انتظر قليلاً ثم حاول مجدداً.',
    502: 'تعذر الاتصال بخدمة المساعد حالياً. يرجى المحاولة لاحقاً.',
    504: 'استغرق إعداد الإجابة وقتاً أطول من المتوقع. يرجى المحاولة مجدداً.',
};

/** Initialize the request-scoped assistant UI on the current patient page. */
export function initializeAssistantConversation(
    root = globalThis.document,
    { httpClient = axios, documentObject = globalThis.document, windowObject = globalThis.window } = {},
) {
    const initialized = new Map();
    root.querySelectorAll('[data-assistant-conversation]').forEach((section) => {
        const state = initializeSection(section, { httpClient, documentObject, windowObject });
        if (state) initialized.set(section, state);
    });
    return initialized;
}

export function getAssistantConversationState(section) {
    const state = states.get(section);
    if (!state) return null;
    return {
        phase: state.busy ? 'loading' : 'idle',
        patientProfileId: state.patientProfileId,
        messages: state.messages.map((message) => ({ ...message })),
    };
}

function initializeSection(section, dependencies) {
    const form = section.querySelector('[data-assistant-form]');
    const input = section.querySelector('[data-assistant-input]');
    const submit = section.querySelector('[data-assistant-submit]');
    const messages = section.querySelector('[data-assistant-messages]');
    const empty = section.querySelector('[data-assistant-empty]');
    const loading = section.querySelector('[data-assistant-loading]');
    const error = section.querySelector('[data-assistant-error]');
    const patientProfileId = String(section.dataset.patientProfileId ?? '');
    const endpoint = section.dataset.assistantEndpoint ?? '';

    if (!form || !input || !submit || !messages || !empty || !loading || !error
        || !/^\d+$/.test(patientProfileId) || !endpoint) {
        return null;
    }

    const state = {
        patientProfileId,
        endpoint,
        active: true,
        busy: false,
        sequence: 0,
        controller: null,
        contextToken: null,
        messages: [],
        form,
        input,
        submit,
        messageList: messages,
        empty,
        loading,
        error,
        ...dependencies,
    };
    states.set(section, state);

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        void submitQuestion(section, state);
    });

    state.windowObject?.addEventListener('pagehide', () => {
        state.active = false;
        clearConversation(section, state);
    });
    state.windowObject?.addEventListener('pageshow', () => reconcilePatientContext(section, state));
    state.windowObject?.addEventListener('popstate', () => reconcilePatientContext(section, state));

    state.documentObject?.querySelectorAll('form.dashboard-logout-form').forEach((logoutForm) => {
        logoutForm.addEventListener('submit', () => {
            state.active = false;
            clearConversation(section, state);
        });
    });

    syncControls(section, state);
    return state;
}

async function submitQuestion(section, state) {
    if (!state.active || state.busy) return;

    const question = String(state.input.value ?? '').trim();
    if (question === '') {
        showError(state, 'اكتب سؤالك أولاً.');
        state.input.focus?.();
        return;
    }

    state.error.hidden = true;
    state.error.textContent = '';
    state.messages.push({ role: 'user', text: question });
    renderMessage(state, 'user', question);
    state.empty.hidden = true;
    state.input.value = '';

    const sequence = ++state.sequence;
    const contextToken = state.contextToken;
    state.contextToken = null;
    const controller = new AbortController();
    state.controller = controller;
    state.busy = true;
    state.loading.hidden = false;
    state.loading.textContent = 'جارٍ إعداد الإجابة…';
    syncControls(section, state);

    try {
        const response = await state.httpClient.post(
            state.endpoint,
            contextToken ? { message: question, context_token: contextToken } : { message: question },
            {
                timeout: REQUEST_TIMEOUT_MS,
                signal: controller.signal,
                withCredentials: true,
                withXSRFToken: true,
            },
        );

        if (sequence !== state.sequence || !state.active) return;

        const result = response?.data;
        state.contextToken = typeof result?.conversation_context === 'string'
            && /^[A-Za-z0-9_-]+\.[a-f0-9]{64}$/.test(result.conversation_context)
            ? result.conversation_context : null;
        if (result?.status === 'completed' && typeof result.explanation === 'string' && result.explanation.trim() !== '') {
            state.messages.push({ role: 'assistant', text: result.explanation });
            renderMessage(state, 'assistant', result.explanation);
        } else if (result?.status === 'error') {
            showError(state, applicationError(result));
        } else {
            showError(state, 'تعذر قراءة إجابة المساعد. يرجى المحاولة مجدداً.');
        }
    } catch (requestError) {
        if (sequence !== state.sequence || controller.signal.aborted || !state.active) return;
        const status = requestError?.response?.status;
        if (status === 401) {
            state.active = false;
            clearConversation(section, state);
            showError(state, HTTP_ERRORS[401]);
        } else {
            showError(state, HTTP_ERRORS[status] ?? 'تعذر الاتصال بالمساعد. تحقق من اتصالك ثم حاول مجدداً.');
        }
    } finally {
        if (sequence === state.sequence) {
            state.controller = null;
            state.busy = false;
            state.loading.hidden = true;
            syncControls(section, state);
        }
    }
}

function renderMessage(state, role, text) {
    const article = state.documentObject.createElement('article');
    article.className = `patient-workspace-assistant-message patient-workspace-assistant-message--${role}`;

    const heading = state.documentObject.createElement('h4');
    heading.textContent = role === 'user' ? 'أنت' : 'المساعد';
    const body = state.documentObject.createElement('p');
    body.textContent = text;
    article.append(heading, body);
    state.messageList.append(article);
    state.messageList.scrollTop = state.messageList.scrollHeight;
}

function applicationError(result) {
    if (typeof result.message === 'string' && result.message.trim() !== '') return result.message;
    return APPLICATION_ERRORS[result.error_category] ?? 'تعذر إعداد الإجابة حالياً. يرجى المحاولة لاحقاً.';
}

function showError(state, message) {
    state.error.textContent = message;
    state.error.hidden = false;
}

function clearConversation(section, state) {
    state.sequence += 1;
    state.controller?.abort();
    state.controller = null;
    state.busy = false;
    state.messages = [];
    state.contextToken = null;
    state.messageList.replaceChildren();
    state.input.value = '';
    state.loading.hidden = true;
    state.error.hidden = true;
    state.error.textContent = '';
    state.empty.hidden = false;
    syncControls(section, state);
}

function syncControls(section, state) {
    state.input.disabled = state.busy || !state.active;
    state.submit.disabled = state.busy || !state.active;
    section.setAttribute('aria-busy', String(state.busy));
}

function reconcilePatientContext(section, state) {
    const pathname = state.windowObject?.location?.pathname;
    const match = typeof pathname === 'string' ? pathname.match(/\/patients\/(\d+)\/workspace\/?$/) : null;
    const nextPatientId = match?.[1] ?? null;

    if (nextPatientId === state.patientProfileId) {
        state.active = true;
        syncControls(section, state);
        return;
    }

    clearConversation(section, state);
    if (nextPatientId === null) {
        state.active = false;
        syncControls(section, state);
        return;
    }

    const nextEndpoint = state.endpoint.replace(/\/patient-profiles\/\d+\/assistant\/?$/, `/patient-profiles/${nextPatientId}/assistant`);
    if (nextEndpoint === state.endpoint) {
        state.active = false;
        syncControls(section, state);
        return;
    }

    state.patientProfileId = nextPatientId;
    state.endpoint = nextEndpoint;
    section.dataset.patientProfileId = nextPatientId;
    section.dataset.assistantEndpoint = nextEndpoint;
    state.active = true;
    syncControls(section, state);
}
