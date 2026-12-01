import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import {
    getAssistantConversationState,
    initializeAssistantConversation,
} from '../../resources/js/intelligence/assistant-conversation.js';

class FakeElement {
    constructor({ value = '', dataset = {}, tagName = 'div' } = {}) {
        this.value = value;
        this.dataset = dataset;
        this.tagName = tagName;
        this.hidden = false;
        this.disabled = false;
        this.scrollTop = 0;
        this.scrollHeight = 0;
        this.attributes = new Map();
        this.listeners = new Map();
        this.children = [];
        this._textContent = '';
    }

    addEventListener(type, callback) {
        const handlers = this.listeners.get(type) ?? [];
        handlers.push(callback);
        this.listeners.set(type, handlers);
    }

    async dispatch(type, event = {}) {
        const handlers = this.listeners.get(type) ?? [];
        return Promise.all(handlers.map((handler) => handler({ preventDefault() {}, ...event })));
    }

    append(...children) { this.children.push(...children); }
    replaceChildren(...children) { this.children = children; }
    setAttribute(name, value) { this.attributes.set(name, value); }
    focus() { this.focused = true; }
    get childElementCount() { return this.children.length; }

    set textContent(value) {
        this._textContent = String(value);
        this.children = [];
    }

    get textContent() {
        return this._textContent + this.children.map((child) => child.textContent).join('');
    }
}

class FakeWindow {
    constructor(pathname) {
        this.location = { pathname };
        this.listeners = new Map();
    }

    addEventListener(type, callback) {
        const handlers = this.listeners.get(type) ?? [];
        handlers.push(callback);
        this.listeners.set(type, handlers);
    }

    dispatch(type) {
        for (const callback of this.listeners.get(type) ?? []) callback();
    }
}

function fixture({ patientId = '55', httpClient = { post: async () => ({ data: completed('إجابة تجريبية.') }) } } = {}) {
    const elements = {
        form: new FakeElement(),
        input: new FakeElement({ value: '' }),
        submit: new FakeElement(),
        messages: new FakeElement(),
        empty: new FakeElement(),
        loading: new FakeElement(),
        error: new FakeElement(),
    };
    elements.loading.hidden = true;
    elements.error.hidden = true;
    const section = new FakeElement({ dataset: {
        assistantEndpoint: `/api/v1/patient-profiles/${patientId}/assistant`,
        patientProfileId: patientId,
    } });
    section.querySelector = (selector) => ({
        '[data-assistant-form]': elements.form,
        '[data-assistant-input]': elements.input,
        '[data-assistant-submit]': elements.submit,
        '[data-assistant-messages]': elements.messages,
        '[data-assistant-empty]': elements.empty,
        '[data-assistant-loading]': elements.loading,
        '[data-assistant-error]': elements.error,
    })[selector] ?? null;
    const logoutForm = new FakeElement();
    const documentObject = {
        createElement: () => new FakeElement(),
        querySelectorAll: (selector) => selector === 'form.dashboard-logout-form' ? [logoutForm] : [],
    };
    const windowObject = new FakeWindow(`/patients/${patientId}/workspace`);
    const root = {
        querySelectorAll: (selector) => selector === '[data-assistant-conversation]' ? [section] : [],
    };
    initializeAssistantConversation(root, { httpClient, documentObject, windowObject });
    return { root, section, elements, logoutForm, windowObject, httpClient };
}

function completed(explanation) {
    return { status: 'completed', language: 'ar', explanation, facts: [], referenced_fact_ids: [] };
}

function deferred() {
    let resolve;
    let reject;
    const promise = new Promise((res, rej) => { resolve = res; reject = rej; });
    return { promise, resolve, reject };
}

test('assistant interface is present in the patient workspace with the Laravel route context', () => {
    const blade = readFileSync(new URL('../../resources/views/patient-workspace/show.blade.php', import.meta.url), 'utf8');
    const layout = readFileSync(new URL('../../resources/views/components/layouts/dashboard.blade.php', import.meta.url), 'utf8');
    const module = readFileSync(new URL('../../resources/js/intelligence/assistant-conversation.js', import.meta.url), 'utf8');
    assert.match(blade, /data-assistant-conversation/);
    assert.match(blade, /route\('api\.v1\.intelligence\.assistant\.conversation'/);
    assert.match(blade, /data-patient-profile-id="\{\{ \$patientProfileId \}\}"/);
    assert.match(blade, /class="patient-workspace-assistant-form"/);
    assert.match(layout, /<html lang="ar" dir="rtl">/);
    assert.match(blade, /maxlength="1000"/);
    assert.doesNotMatch(blade, /localStorage|sessionStorage/);
    assert.doesNotMatch(module, /localStorage|sessionStorage/);
});

test('question uses the selected patient endpoint, exact body, credentials, and CSRF options', async () => {
    let request;
    const view = fixture({ httpClient: { post: async (...args) => { request = args; return { data: completed('تمت الإجابة.') }; } } });
    view.elements.input.value = 'ما آخر قراءة لضغط الدم؟';
    await view.elements.form.dispatch('submit');

    assert.equal(request[0], '/api/v1/patient-profiles/55/assistant');
    assert.deepEqual(request[1], { message: 'ما آخر قراءة لضغط الدم؟' });
    assert.deepEqual(request[2], { timeout: 30_000, signal: request[2].signal, withCredentials: true, withXSRFToken: true });
});

test('user question and returned Arabic answer are displayed as text', async () => {
    const view = fixture({ httpClient: { post: async () => ({ data: completed('<b>إجابة آمنة كنص</b>') }) } });
    view.elements.input.value = 'هل توجد قراءة؟';
    await view.elements.form.dispatch('submit');

    assert.match(view.elements.messages.textContent, /هل توجد قراءة؟/);
    assert.match(view.elements.messages.textContent, /<b>إجابة آمنة كنص<\/b>/);
    assert.equal(view.elements.messages.children[1].children[1].children.length, 0);
    assert.deepEqual(getAssistantConversationState(view.section).messages.map((item) => item.role), ['user', 'assistant']);
});

test('loading state blocks duplicate submissions until the request settles', async () => {
    const pending = deferred();
    let calls = 0;
    const view = fixture({ httpClient: { post: () => { calls += 1; return pending.promise; } } });
    view.elements.input.value = 'سؤال واحد';
    await view.elements.form.dispatch('submit');

    assert.equal(view.elements.loading.hidden, false);
    assert.equal(view.elements.submit.disabled, true);
    assert.equal(view.section.attributes.get('aria-busy'), 'true');
    view.elements.input.value = 'سؤال مكرر';
    await view.elements.form.dispatch('submit');
    assert.equal(calls, 1);

    pending.resolve({ data: completed('انتهى.') });
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(view.elements.loading.hidden, true);
    assert.equal(view.elements.submit.disabled, false);
});

test('empty questions are not submitted and receive a clear prompt', async () => {
    let calls = 0;
    const view = fixture({ httpClient: { post: async () => { calls += 1; return { data: completed('غير متوقع') }; } } });
    view.elements.input.value = '   ';
    await view.elements.form.dispatch('submit');

    assert.equal(calls, 0);
    assert.equal(view.elements.error.textContent, 'اكتب سؤالك أولاً.');
    assert.equal(view.elements.input.focused, true);
});

test('a second question can be sent after a successful response', async () => {
    let calls = 0;
    const view = fixture({ httpClient: { post: async () => ({ data: completed(`إجابة ${++calls}`) }) } });
    for (const question of ['الأول', 'الثاني']) {
        view.elements.input.value = question;
        await view.elements.form.dispatch('submit');
    }

    assert.equal(calls, 2);
    assert.match(view.elements.messages.textContent, /إجابة 2/);
});

test('only the returned scoped context token is sent with the next turn and is consumed once', async () => {
    const token = `${Buffer.from('semantic-reference').toString('base64url')}.${'a'.repeat(64)}`;
    const requests = [];
    let calls = 0;
    const view = fixture({ httpClient: { post: async (_url, body) => {
        requests.push(body);
        calls += 1;
        return { data: calls === 1 ? { ...completed('تم.'), conversation_context: token } : completed('تمت المقارنة.') };
    } } });
    view.elements.input.value = 'سؤال التحليل الأول';
    await view.elements.form.dispatch('submit');
    view.elements.input.value = 'قارنها بالأسبوع الماضي.';
    await view.elements.form.dispatch('submit');
    view.elements.input.value = 'سؤال لاحق';
    await view.elements.form.dispatch('submit');

    assert.deepEqual(requests, [
        { message: 'سؤال التحليل الأول' },
        { message: 'قارنها بالأسبوع الماضي.', context_token: token },
        { message: 'سؤال لاحق' },
    ]);
});

test('changing patient clears semantic context before sending another question', async () => {
    const token = `${Buffer.from('semantic-reference').toString('base64url')}.${'b'.repeat(64)}`;
    const requests = [];
    const view = fixture({ httpClient: { post: async (_url, body) => {
        requests.push(body);
        return { data: { ...completed('تم.'), conversation_context: token } };
    } } });
    view.elements.input.value = 'سؤال أول';
    await view.elements.form.dispatch('submit');
    view.windowObject.location.pathname = '/patients/88/workspace';
    view.windowObject.dispatch('popstate');
    view.elements.input.value = 'سؤال مريض آخر';
    await view.elements.form.dispatch('submit');
    assert.deepEqual(requests, [{ message: 'سؤال أول' }, { message: 'سؤال مريض آخر' }]);
});

test('application errors display the Laravel message without breaking the conversation', async () => {
    const view = fixture({ httpClient: { post: async () => ({ data: { status: 'error', message: 'السؤال غير مدعوم حالياً.' } }) } });
    view.elements.input.value = 'اعرض قائمة الأدوية';
    await view.elements.form.dispatch('submit');

    assert.equal(view.elements.error.textContent, 'السؤال غير مدعوم حالياً.');
    assert.equal(view.elements.input.disabled, false);
});

test('network and server failures map to safe Arabic messages', async (context) => {
    for (const [label, error, expected] of [
        ['network', new Error('network details must not be shown'), 'تعذر الاتصال بالمساعد. تحقق من اتصالك ثم حاول مجدداً.'],
        ['server', Object.assign(new Error('upstream details'), { response: { status: 500 } }), 'تعذر الاتصال بالمساعد. تحقق من اتصالك ثم حاول مجدداً.'],
        ['forbidden', Object.assign(new Error('forbidden'), { response: { status: 403 } }), 'ليس لديك صلاحية الوصول إلى بيانات هذا الملف.'],
    ]) {
        await context.test(label, async () => {
            const view = fixture({ httpClient: { post: async () => { throw error; } } });
            view.elements.input.value = 'سؤال تجريبي';
            await view.elements.form.dispatch('submit');
            assert.equal(view.elements.error.textContent, expected);
            assert.doesNotMatch(view.elements.error.textContent, /upstream|network details/);
        });
    }
});

test('changing patient context clears messages and subsequent requests use the new profile', async () => {
    const view = fixture();
    view.elements.input.value = 'سؤال للمريض الأول';
    await view.elements.form.dispatch('submit');
    assert.match(view.elements.messages.textContent, /سؤال للمريض الأول/);

    view.windowObject.location.pathname = '/patients/88/workspace';
    view.windowObject.dispatch('popstate');
    assert.equal(view.elements.messages.textContent, '');
    assert.equal(getAssistantConversationState(view.section).patientProfileId, '88');

    let endpoint;
    view.httpClient.post = async (url) => { endpoint = url; return { data: completed('إجابة المريض الجديد.') }; };
    view.elements.input.value = 'سؤال للمريض الجديد';
    await view.elements.form.dispatch('submit');
    assert.equal(endpoint, '/api/v1/patient-profiles/88/assistant');
});

test('late response from a previous patient cannot appear after a patient switch', async () => {
    const pending = deferred();
    const view = fixture({ httpClient: { post: () => pending.promise } });
    view.elements.input.value = 'سؤال قديم';
    await view.elements.form.dispatch('submit');

    view.windowObject.location.pathname = '/patients/88/workspace';
    view.windowObject.dispatch('popstate');
    pending.resolve({ data: completed('إجابة تخص المريض السابق.') });
    await new Promise((resolve) => setImmediate(resolve));

    assert.equal(view.elements.messages.textContent, '');
    assert.equal(view.elements.empty.hidden, false);
    assert.equal(getAssistantConversationState(view.section).messages.length, 0);
});

test('leaving the page aborts pending work and clears visible conversation', async () => {
    const pending = deferred();
    const view = fixture({ httpClient: { post: (_url, _body, options) => { viewSignal = options.signal; return pending.promise; } } });
    let viewSignal;
    view.elements.input.value = 'سؤال قبل مغادرة الصفحة';
    await view.elements.form.dispatch('submit');
    view.windowObject.dispatch('pagehide');
    pending.resolve({ data: completed('إجابة متأخرة.') });
    await new Promise((resolve) => setImmediate(resolve));

    assert.equal(viewSignal.aborted, true);
    assert.equal(view.elements.messages.textContent, '');
    assert.equal(view.elements.submit.disabled, true);
});

test('logout submission and expired sessions clear patient-specific messages', async (context) => {
    await context.test('logout form', async () => {
        const view = fixture();
        view.elements.input.value = 'سؤال خاص';
        await view.elements.form.dispatch('submit');
        await view.logoutForm.dispatch('submit');
        assert.equal(view.elements.messages.textContent, '');
        assert.equal(view.elements.submit.disabled, true);
    });

    await context.test('401 response', async () => {
        const view = fixture({ httpClient: { post: async () => { throw Object.assign(new Error('unauthorized'), { response: { status: 401 } }); } } });
        view.elements.input.value = 'سؤال خاص';
        await view.elements.form.dispatch('submit');
        assert.equal(view.elements.messages.textContent, '');
        assert.equal(view.elements.error.textContent, 'انتهت جلسة الدخول. أُزيلت المحادثة؛ يرجى تسجيل الدخول مجدداً.');
        assert.equal(view.elements.submit.disabled, true);
    });
});
