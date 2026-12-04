import './bootstrap';
import { initializeHealthReadingTimestampForms } from './health-data/reading-form.js';
import { formatUtcDatabaseDateTime } from './health-data/timestamp-display.js';
import { initializeAnalyticsControls } from './intelligence/analytics-controls.js';
import { initializeAssistantConversation } from './intelligence/assistant-conversation.js';
import { initializeTelegramLinkCopy } from './user-management/telegram-linking.js';

initializeHealthReadingTimestampForms();
initializeAnalyticsControls();
initializeAssistantConversation();
initializeTelegramLinkCopy();
document.querySelectorAll('[data-health-utc-timestamp][data-utc-value]').forEach((element) => {
    const formatted = formatUtcDatabaseDateTime(element.dataset.utcValue);
    if (formatted) element.textContent = formatted;
});

const root = document.documentElement;
const savedTheme = localStorage.getItem('sanad-theme');

function applyTheme(theme) {
    root.dataset.theme = theme;
    document.querySelectorAll('[data-theme-toggle]').forEach((button) => {
        const label = theme === 'dark' ? 'تفعيل الوضع الفاتح' : 'تفعيل الوضع الداكن';
        button.setAttribute('aria-label', label);
        button.setAttribute('title', label);
    });
}

applyTheme(savedTheme || 'light');

document.querySelectorAll('[data-theme-toggle]').forEach((button) => {
    button.addEventListener('click', () => {
        const theme = root.dataset.theme === 'dark' ? 'light' : 'dark';
        localStorage.setItem('sanad-theme', theme);
        applyTheme(theme);
    });
});

const menuButton = document.querySelector('[data-menu-button]');
const menu = document.querySelector('[data-mobile-menu]');

menuButton?.addEventListener('click', () => {
    const open = menu.dataset.open !== 'true';
    menu.dataset.open = String(open);
    menuButton.setAttribute('aria-expanded', String(open));
});

const installBar = document.querySelector('[data-install-bar]');
const installButton = document.querySelector('[data-install-button]');
const dismissButton = document.querySelector('[data-install-dismiss]');
const standalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
const isIos = /iPad|iPhone|iPod/.test(navigator.userAgent) && !window.MSStream;
let installPrompt;

function showInstallBar() {
    if (!standalone && !sessionStorage.getItem('sanad-install-dismissed')) {
        installBar?.setAttribute('data-visible', 'true');
    }
}

function hideInstallBar() {
    installBar?.removeAttribute('data-visible');
}

window.addEventListener('beforeinstallprompt', (event) => {
    event.preventDefault();
    installPrompt = event;
    showInstallBar();
});

if (isIos && !standalone) {
    const copy = installBar?.querySelector('.install-copy');
    if (copy) copy.textContent = 'لتثبيت سند على جهازك، اضغط على زر المشاركة في المتصفح ثم اختر إضافة إلى الشاشة الرئيسية.';
    if (installButton) installButton.hidden = true;
    showInstallBar();
}

installButton?.addEventListener('click', async () => {
    if (isIos || !installPrompt) return;
    installPrompt.prompt();
    await installPrompt.userChoice;
    installPrompt = null;
    hideInstallBar();
});

dismissButton?.addEventListener('click', () => {
    sessionStorage.setItem('sanad-install-dismissed', 'true');
    hideInstallBar();
});

window.addEventListener('appinstalled', () => {
    installPrompt = null;
    hideInstallBar();
});

// Service workers and PWA installation require HTTPS in production. Localhost is a secure development exception.
if ('serviceWorker' in navigator && window.isSecureContext) {
    window.addEventListener('load', () => navigator.serviceWorker.register('/service-worker.js').catch(() => {}));
}

const dashboardMenuButton = document.querySelector('[data-dashboard-menu-button]');
const dashboardSidebarToggle = document.querySelector('[data-dashboard-sidebar-toggle]');
const dashboardDrawer = document.querySelector('[data-dashboard-drawer]');
const dashboardOverlay = document.querySelector('[data-dashboard-overlay]');
const dashboardCloseButton = document.querySelector('[data-dashboard-menu-close]');
const dashboardWorkspace = document.querySelector('[data-dashboard-workspace]');
const dashboardSkipLink = document.querySelector('.dashboard-body > .skip-link');

function setDashboardSidebarCollapsed(collapsed) {
    root.dataset.sidebar = collapsed ? 'collapsed' : 'expanded';
    dashboardSidebarToggle?.setAttribute('aria-expanded', String(!collapsed));
    const label = collapsed ? 'توسيع القائمة الجانبية' : 'طي القائمة الجانبية';
    dashboardSidebarToggle?.setAttribute('aria-label', label);
    dashboardSidebarToggle?.setAttribute('title', label);
    localStorage.setItem('sanad-sidebar-collapsed', String(collapsed));
}

setDashboardSidebarCollapsed(root.dataset.sidebar === 'collapsed');
dashboardSidebarToggle?.addEventListener('click', () => {
    setDashboardSidebarCollapsed(root.dataset.sidebar !== 'collapsed');
});

function dashboardDrawerFocusableElements() {
    return [...(dashboardDrawer?.querySelectorAll('a[href], button:not([disabled]), [tabindex]:not([tabindex="-1"])') ?? [])]
        .filter((element) => !element.hasAttribute('inert'));
}

function setDashboardDrawer(open, restoreFocus = true) {
    if (!dashboardDrawer || !dashboardMenuButton) return;

    document.body.classList.toggle('dashboard-drawer-open', open);
    dashboardDrawer.setAttribute('aria-hidden', String(!open));
    dashboardDrawer.toggleAttribute('inert', !open);
    dashboardWorkspace?.toggleAttribute('inert', open);
    dashboardSkipLink?.toggleAttribute('inert', open);
    dashboardMenuButton.setAttribute('aria-expanded', String(open));
    if (open) dashboardCloseButton?.focus();
    if (!open && restoreFocus) dashboardMenuButton.focus();
}

dashboardMenuButton?.addEventListener('click', () => setDashboardDrawer(true));
dashboardCloseButton?.addEventListener('click', () => setDashboardDrawer(false));
dashboardOverlay?.addEventListener('click', () => setDashboardDrawer(false));
dashboardDrawer?.querySelectorAll('.dashboard-nav-item').forEach((item) => item.addEventListener('click', () => setDashboardDrawer(false)));

const dashboardDesktopLayout = window.matchMedia('(min-width: 1024px)');
dashboardDesktopLayout.addEventListener('change', ({ matches }) => {
    if (matches && document.body.classList.contains('dashboard-drawer-open')) setDashboardDrawer(false, false);
});

window.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && document.body.classList.contains('dashboard-drawer-open')) setDashboardDrawer(false);

    if (event.key === 'Tab' && document.body.classList.contains('dashboard-drawer-open')) {
        const focusable = dashboardDrawerFocusableElements();
        if (!focusable.length) return;

        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    }
});

function medicationScheduleValues(value) {
    if (Array.isArray(value)) return value.filter((item) => typeof item === 'string' && item !== '');
    if (typeof value === 'string') return value.split(',').map((item) => item.trim()).filter(Boolean);
    return [];
}

function detectedTimeZone() {
    try {
        const timeZone = Intl.DateTimeFormat().resolvedOptions().timeZone;
        if (!timeZone) return '';
        new Intl.DateTimeFormat(undefined, { timeZone });
        return timeZone;
    } catch {
        return '';
    }
}

document.querySelectorAll('[data-medication-schedule]').forEach((schedule) => {
    const frequency = schedule.querySelector('[data-schedule-frequency]');
    const intervalGroup = schedule.querySelector('[data-schedule-interval]');
    const interval = schedule.querySelector('[data-schedule-interval-input]');
    const timesGroup = schedule.querySelector('[data-schedule-times]');
    const times = schedule.querySelector('[data-schedule-time-inputs]');
    const addTime = schedule.querySelector('[data-schedule-add-time]');
    const daysGroup = schedule.querySelector('[data-schedule-days]');
    const days = [...schedule.querySelectorAll('[data-schedule-day]')];
    const timezone = schedule.querySelector('[data-schedule-timezone]');
    if (!frequency || !intervalGroup || !interval || !timesGroup || !times || !addTime || !daysGroup || !timezone) return;

    const fixedTimeCounts = { once_daily: 1, twice_daily: 2, three_times_daily: 3, four_times_daily: 4, every_n_hours: 1 };
    const initialTimes = medicationScheduleValues(schedule.dataset.initialTimes ? JSON.parse(schedule.dataset.initialTimes) : []);
    const initialDays = medicationScheduleValues(schedule.dataset.initialDays ? JSON.parse(schedule.dataset.initialDays) : []);
    const savedTimezone = schedule.dataset.savedTimezone;
    const isScheduleUpdate = savedTimezone !== undefined && savedTimezone !== '';
    let rememberedTimes = initialTimes;

    if (!isScheduleUpdate && !timezone.value) timezone.value = detectedTimeZone();
    days.forEach((day) => { day.checked = initialDays.includes(day.value); });

    function setGroup(group, visible) {
        group.hidden = !visible;
        group.querySelectorAll('input, select, button').forEach((control) => { control.disabled = !visible; });
    }

    function currentTimes() {
        return [...times.querySelectorAll('input[type="time"]')].map((input) => input.value).filter(Boolean);
    }

    function renderTimes(count, canAdjust) {
        const values = [...currentTimes(), ...rememberedTimes].filter((value, index, valuesList) => value && valuesList.indexOf(value) === index).slice(0, 24);
        rememberedTimes = values;
        const total = count ?? Math.max(values.length, 1);
        times.replaceChildren();
        for (let index = 0; index < total; index += 1) {
            const wrapper = document.createElement('div');
            wrapper.className = 'medication-management-time-input';
            const label = document.createElement('label');
            const input = document.createElement('input');
            const id = `${times.dataset.timesIdPrefix}-${index + 1}`;
            label.htmlFor = id;
            label.textContent = `الجرعة ${index + 1}`;
            input.type = 'time';
            input.id = id;
            input.name = times.dataset.timesName;
            input.value = values[index] ?? '';
            input.required = true;
            input.dir = 'ltr';
            input.addEventListener('input', () => { rememberedTimes = currentTimes(); });
            wrapper.append(label, input);
            if (canAdjust && total > 1) {
                const remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'button button-plain medication-management-remove-time';
                remove.textContent = `إزالة الجرعة ${index + 1}`;
                remove.addEventListener('click', () => {
                    rememberedTimes = currentTimes().filter((_, valueIndex) => valueIndex !== index);
                    renderTimes(null, true);
                });
                wrapper.append(remove);
            }
            times.append(wrapper);
        }
        addTime.hidden = !canAdjust || total >= 24;
        addTime.disabled = !canAdjust || total >= 24;
    }

    function refreshSchedule() {
        const selected = frequency.value;
        const showTimes = selected !== '';
        const showInterval = selected === 'every_n_hours';
        const showDays = selected === 'selected_days';
        const canAdjustTimes = selected === 'custom_times' || selected === 'selected_days';
        setGroup(intervalGroup, showInterval);
        setGroup(timesGroup, showTimes);
        setGroup(daysGroup, showDays);
        if (showTimes) renderTimes(fixedTimeCounts[selected] ?? null, canAdjustTimes);
    }

    addTime.addEventListener('click', () => {
        rememberedTimes = currentTimes();
        if (rememberedTimes.length < 24) renderTimes(rememberedTimes.length + 1, true);
        const timeInputs = times.querySelectorAll('input[type="time"]');
        timeInputs[timeInputs.length - 1]?.focus();
    });
    frequency.addEventListener('change', refreshSchedule);
    refreshSchedule();
});
