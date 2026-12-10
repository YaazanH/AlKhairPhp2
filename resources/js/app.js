import { addressInput } from './address-completion';
import jsQR from 'jsqr';
import {
    attachCameraStream,
    prepareInlineCameraVideo,
    requestCameraStream,
    shouldUseCanvasCameraPreview,
} from './quick-attendance-camera';
import { debounceSearch } from './search-debounce';
import { closeOtherCurriculumDetailsTables } from './curriculum-details-accordion';
import { groupOptionColumns, fitGroupOptionColumnWidths, widestGroupOptionColumnWidths, stableGroupOptionRowWidth, fitGroupOptionText, containedGroupMenu, visibleMenuTrigger } from './group-option-layout';
import './offline-attendance';
import './tenant-import';

window.addressInput = addressInput;

const clearableTextboxSelector = [
    'input:not([type])',
    'input[type="text"]',
    'input[type="search"]',
    'input[type="email"]',
    'input[type="tel"]',
    'input[type="url"]',
    'input[type="number"]',
    'textarea',
].join(',');

function normalizedTextboxLabel(label) {
    if (!label) return '';

    const copy = label.cloneNode(true);
    copy.querySelectorAll('input, select, textarea, button, svg').forEach((element) => element.remove());

    return copy.textContent
        .replace(/[＊*]\s*$/u, '')
        .replace(/\s+/gu, ' ')
        .trim();
}

function textboxLabel(control) {
    const ariaLabel = control.getAttribute('aria-label')?.trim();
    if (ariaLabel) return ariaLabel;

    if (control.id) {
        const explicitLabel = document.querySelector(`label[for="${CSS.escape(control.id)}"]`);
        const labelText = normalizedTextboxLabel(explicitLabel);
        if (labelText) return labelText;
    }

    const wrappingLabel = control.closest('label');
    const wrappingLabelText = normalizedTextboxLabel(wrappingLabel);
    if (wrappingLabelText) return wrappingLabelText;

    let container = control.parentElement;
    for (let depth = 0; container && depth < 4; depth += 1, container = container.parentElement) {
        const nearbyLabel = Array.from(container.children)
            .find((child) => child instanceof HTMLLabelElement);
        const labelText = normalizedTextboxLabel(nearbyLabel);
        if (labelText) return labelText;
    }

    return '';
}

function initializeClearableTextboxPlaceholders(root = document) {
    const controls = [];

    if (root.matches?.(clearableTextboxSelector)) controls.push(root);
    controls.push(...(root.querySelectorAll?.(clearableTextboxSelector) || []));

    controls.forEach((control) => {
        if (
            control.disabled
            || control.readOnly
            || control.matches('[data-clearable="false"], [data-no-auto-placeholder]')
            || control.getAttribute('placeholder')?.trim()
        ) return;

        const label = textboxLabel(control);
        if (label) control.setAttribute('placeholder', label);
    });
}

document.addEventListener('DOMContentLoaded', () => initializeClearableTextboxPlaceholders());
document.addEventListener('livewire:navigated', () => initializeClearableTextboxPlaceholders());
document.addEventListener('livewire:initialized', () => {
    window.Livewire?.hook('morph.updated', ({ el }) => initializeClearableTextboxPlaceholders(el));
    window.Livewire?.hook('morph.added', ({ el }) => initializeClearableTextboxPlaceholders(el));
});

document.addEventListener('toggle', (event) => {
    const openedTable = event.target;
    if (!(openedTable instanceof HTMLDetailsElement)) return;

    closeOtherCurriculumDetailsTables(openedTable);
}, true);

const delayedSearchInputs = new WeakMap();
document.addEventListener('input', (event) => {
    const input = event.target;
    if (!(input instanceof HTMLInputElement) || !input.matches('[data-search-debounce]')) return;

    if (!delayedSearchInputs.has(input)) {
        delayedSearchInputs.set(input, debounceSearch(() => {
            if (input.isConnected) input.dispatchEvent(new Event('search-debounced'));
        }));
    }
    delayedSearchInputs.get(input)();
});

const adminConfirmState = {
    activeElement: null,
    componentId: null,
    method: null,
    params: [],
    form: null,
    submitter: null,
};
const confirmedAdminForms = new WeakSet();
let adminConfirmDelegatedListenersBound = false;
let applicationModalScrollY = null;
let applicationModalObserver = null;
let applicationModalObservedBody = null;

function isVisibleApplicationModal(modal) {
    if (modal.closest('[hidden], [aria-hidden="true"]') !== null) return false;

    const style = window.getComputedStyle(modal);

    return style.display !== 'none' && style.visibility !== 'hidden';
}

function hasOpenApplicationModal() {
    return Array.from(document.querySelectorAll('.admin-modal, dialog[open], [role="dialog"][aria-modal="true"]'))
        .some(isVisibleApplicationModal);
}

function syncApplicationModalScrollLock() {
    if (!document.body) return;

    const shouldLock = hasOpenApplicationModal();

    if (shouldLock) {
        if (applicationModalScrollY === null) applicationModalScrollY = window.scrollY;

        const scrollOffset = `${applicationModalScrollY}px`;
        if (document.body.style.getPropertyValue('--application-modal-scroll-y') !== scrollOffset) {
            document.body.style.setProperty('--application-modal-scroll-y', scrollOffset);
        }
        if (!document.documentElement.classList.contains('application-modal-open')) {
            document.documentElement.classList.add('application-modal-open');
        }
        if (!document.body.classList.contains('application-modal-open')) {
            document.body.classList.add('application-modal-open');
        }

        return;
    }

    const scrollY = applicationModalScrollY;
    applicationModalScrollY = null;
    if (document.documentElement.classList.contains('application-modal-open')) {
        document.documentElement.classList.remove('application-modal-open');
    }
    if (document.body.classList.contains('application-modal-open')) {
        document.body.classList.remove('application-modal-open');
    }
    if (document.body.style.getPropertyValue('--application-modal-scroll-y')) {
        document.body.style.removeProperty('--application-modal-scroll-y');
    }
    if (scrollY !== null) window.requestAnimationFrame(() => window.scrollTo(window.scrollX, scrollY));
}

function startApplicationModalScrollLock() {
    syncApplicationModalScrollLock();

    if (!document.body || applicationModalObservedBody === document.body) return;

    applicationModalObserver?.disconnect();
    applicationModalObserver = new MutationObserver(syncApplicationModalScrollLock);
    applicationModalObserver.observe(document.body, {
        childList: true,
        subtree: true,
        attributes: true,
        attributeFilter: ['hidden', 'open', 'aria-hidden', 'class', 'style'],
    });
    applicationModalObservedBody = document.body;
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', startApplicationModalScrollLock, { once: true });
} else {
    startApplicationModalScrollLock();
}
document.addEventListener('livewire:navigated', startApplicationModalScrollLock);
window.addEventListener('pageshow', startApplicationModalScrollLock);
window.addEventListener('focus', startApplicationModalScrollLock);
document.addEventListener('visibilitychange', () => {
    if (!document.hidden) startApplicationModalScrollLock();
});

function parseLivewireAction(expression) {
    if (!expression) {
        return null;
    }

    let payload = null;
    const normalizedExpression = expression.trim();
    const bareMethodCall = normalizedExpression.match(/^([A-Za-z_$][\w$]*)$/);
    const directMethodCall = normalizedExpression.match(/^([A-Za-z_$][\w$]*)\s*\(/);

    if (bareMethodCall) {
        return {
            method: bareMethodCall[1],
            params: [],
        };
    }

    try {
        const context = new Proxy({}, {
            get(_target, property) {
                return (...args) => {
                    payload = {
                        method: String(property),
                        params: args,
                    };
                };
            },
        });

        if (directMethodCall) {
            Function('ctx', `ctx.${normalizedExpression};`)(context);
        } else {
            Function('ctx', `with (ctx) { ${normalizedExpression}; }`)(context);
        }
    } catch (_error) {
        return null;
    }

    return payload;
}

function resolveLivewireConfirmAction(trigger) {
    let expression = trigger.getAttribute('wire:click')?.trim() || '';
    let componentRoot = trigger.closest('[wire\\:id]');

    while (expression.startsWith('$parent.')) {
        componentRoot = componentRoot?.parentElement?.closest('[wire\\:id]');
        expression = expression.slice('$parent.'.length);
    }

    const action = parseLivewireAction(expression);
    return action && componentRoot
        ? { ...action, componentId: componentRoot.getAttribute('wire:id') }
        : null;
}

function adminConfirmElements() {
    return {
        modal: document.getElementById('admin-confirm-modal'),
        title: document.getElementById('admin-confirm-title'),
        message: document.getElementById('admin-confirm-message'),
        statement: document.getElementById('admin-confirm-statement'),
        question: document.getElementById('admin-confirm-question'),
        accept: document.getElementById('admin-confirm-accept'),
        closeButtons: document.querySelectorAll('[data-admin-confirm-close]'),
    };
}

function splitAdminConfirmMessage(value, fallbackQuestion = '') {
    const sentences = String(value ?? '')
        .replace(/\r\n?/g, '\n')
        .split(/\n+/u)
        .flatMap((paragraph) => paragraph.match(/[^.!?؟]+(?:[.!?؟]+|$)/gu) ?? [])
        .map((sentence) => sentence.trim())
        .filter(Boolean);
    const questions = sentences.filter((sentence) => /[?؟]$/u.test(sentence));
    const statements = sentences.filter((sentence) => !/[?؟]$/u.test(sentence));

    return {
        statement: statements.join(' '),
        question: questions.join(' ') || fallbackQuestion,
    };
}

function resetAdminConfirmState() {
    adminConfirmState.componentId = null;
    adminConfirmState.method = null;
    adminConfirmState.params = [];
    adminConfirmState.form = null;
    adminConfirmState.submitter = null;
}

function closeAdminConfirm() {
    const { modal } = adminConfirmElements();

    if (!modal || modal.hidden) {
        return;
    }

    modal.hidden = true;
    modal.setAttribute('aria-hidden', 'true');
    syncApplicationModalScrollLock();

    const activeElement = adminConfirmState.activeElement;
    resetAdminConfirmState();
    adminConfirmState.activeElement = null;

    if (activeElement instanceof HTMLElement) {
        activeElement.focus();
    }
}

function openAdminConfirm(options = {}) {
    const { modal, title, message, statement, question, accept } = adminConfirmElements();

    if (!modal || !title || !message || !statement || !question || !accept) {
        return;
    }

    adminConfirmState.activeElement = document.activeElement instanceof HTMLElement
        ? document.activeElement
        : null;
    adminConfirmState.componentId = options.componentId ?? null;
    adminConfirmState.method = options.method ?? null;
    adminConfirmState.params = Array.isArray(options.params) ? options.params : [];
    adminConfirmState.form = options.form ?? null;
    adminConfirmState.submitter = options.submitter ?? null;

    title.textContent = options.title ?? modal.dataset.defaultTitle ?? 'Confirm action';
    const messageParts = splitAdminConfirmMessage(
        options.message ?? modal.dataset.defaultMessage ?? '',
        modal.dataset.defaultQuestion ?? '',
    );
    statement.textContent = messageParts.statement;
    statement.hidden = messageParts.statement === '';
    question.textContent = messageParts.question;
    question.hidden = messageParts.question === '';
    const confirmLabel = options.confirmLabel ?? modal.dataset.defaultConfirmLabel ?? 'Continue';
    accept.setAttribute('aria-label', confirmLabel);
    accept.setAttribute('title', confirmLabel);
    accept.dataset.modalActionForceKind = options.actionKind ?? 'approve';

    modal.hidden = false;
    modal.setAttribute('aria-hidden', 'false');
    syncApplicationModalScrollLock();

    requestAnimationFrame(() => {
        accept.focus();
    });
}

function confirmAdminAction() {
    const { componentId, form, method, params, submitter } = adminConfirmState;

    closeAdminConfirm();

    if (form instanceof HTMLFormElement) {
        const livewireConfirmMessage = form.getAttribute('wire:confirm');

        confirmedAdminForms.add(form);

        if (livewireConfirmMessage !== null) {
            form.removeAttribute('wire:confirm');
        }

        if (typeof form.requestSubmit === 'function') {
            const validSubmitter = submitter instanceof HTMLButtonElement || submitter instanceof HTMLInputElement
                ? submitter
                : undefined;

            form.requestSubmit(validSubmitter);
        } else {
            form.submit();
        }

        if (livewireConfirmMessage !== null) {
            form.setAttribute('wire:confirm', livewireConfirmMessage);
        }

        return;
    }

    if (!componentId || !method || !window.Livewire) {
        return;
    }

    const component = window.Livewire.find(componentId);

    if (!component) {
        return;
    }

    component.call(method, ...params);
}

function handleLivewireConfirm(event) {
    const trigger = event.target instanceof Element
        ? event.target.closest('[wire\\:confirm][wire\\:click]')
        : null;

    if (!trigger) {
        return;
    }

    event.preventDefault();
    event.stopImmediatePropagation();

    const action = resolveLivewireConfirmAction(trigger);

    if (!action) {
        return;
    }

    openAdminConfirm({
        componentId: action.componentId,
        method: action.method,
        params: action.params,
        title: trigger.dataset.confirmTitle,
        message: trigger.getAttribute('wire:confirm'),
        confirmLabel: trigger.dataset.confirmLabel,
        actionKind: modalActionKind(trigger) ?? 'approve',
    });
}

function handleFormConfirm(event) {
    const form = event.target instanceof HTMLFormElement
        ? event.target.closest('form[data-admin-confirm-message], form[wire\\:confirm]')
        : null;

    if (!form) {
        return;
    }

    if (confirmedAdminForms.has(form)) {
        confirmedAdminForms.delete(form);

        return;
    }

    event.preventDefault();
    event.stopImmediatePropagation();

    openAdminConfirm({
        form,
        submitter: event.submitter,
        title: form.dataset.adminConfirmTitle,
        message: form.dataset.adminConfirmMessage ?? form.getAttribute('wire:confirm'),
        confirmLabel: form.dataset.adminConfirmLabel,
        actionKind: event.submitter instanceof Element ? modalActionKind(event.submitter) ?? 'approve' : 'approve',
    });
}

function registerAdminConfirmListeners() {
    const { accept, closeButtons, modal } = adminConfirmElements();

    if (!modal) {
        return;
    }

    if (!adminConfirmDelegatedListenersBound) {
        adminConfirmDelegatedListenersBound = true;

        document.addEventListener('click', handleLivewireConfirm, true);
        document.addEventListener('submit', handleFormConfirm, true);

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                closeAdminConfirm();
            }
        });
    }

    if (modal.dataset.bound !== 'true') {
        modal.dataset.bound = 'true';

        accept?.addEventListener('click', confirmAdminAction);

        closeButtons.forEach((element) => {
            element.addEventListener('click', closeAdminConfirm);
        });
    }
}

window.AdminConfirm = {
    close: closeAdminConfirm,
    open: openAdminConfirm,
};

document.addEventListener('DOMContentLoaded', registerAdminConfirmListeners);
document.addEventListener('livewire:navigated', registerAdminConfirmListeners);

const SEARCHABLE_SELECT_BINDING_VERSION = '16';
const STUDENT_PROGRESS_SELECTION_MINIMUM_VISIBLE_MS = 650;
const deferredSearchableSelectSelections = new Map();
let searchableSelectOpenSuppressedUntil = 0;

function suppressSearchableSelectOpen(duration = 400) {
    searchableSelectOpenSuppressedUntil = Math.max(
        searchableSelectOpenSuppressedUntil,
        Date.now() + duration,
    );
}

function searchableSelectOpenIsSuppressed() {
    return Date.now() < searchableSelectOpenSuppressedUntil;
}

function searchableSelectBinding(select) {
    return Array.from(select.attributes)
        .find((attribute) => attribute.name.startsWith('wire:model'))
        ?.value
        ?.toLowerCase() || '';
}

function searchableSelectPlaceholderOption(select) {
    const options = Array.from(select.options).filter((option) => !option.disabled && !option.hidden);
    const emptyOption = options.find((option) => option.value === '');

    if (emptyOption) {
        return emptyOption;
    }

    const isFilterControl = searchableSelectBinding(select).includes('filter')
        || select.id.toLowerCase().includes('filter')
        || Boolean(select.closest('.admin-filter-field, [data-mobile-table-filter-controls]'));

    return isFilterControl ? options.find((option) => option.value === 'all') || null : null;
}

function searchableSelectPlaceholderValue(select) {
    return searchableSelectPlaceholderOption(select)?.value ?? '';
}

function searchableSelectHasValue(select) {
    const placeholderOption = searchableSelectPlaceholderOption(select);

    return select.value !== '' && select.value !== placeholderOption?.value;
}

function createSearchableSelectChevron(inputMode = false) {
    const chevron = document.createElement('span');
    chevron.className = `searchable-select__chevron${inputMode ? ' searchable-select__chevron--input' : ''}`;
    chevron.setAttribute('aria-hidden', 'true');
    chevron.innerHTML = '<svg viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="m4 6 4 4 4-4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" /></svg>';

    return chevron;
}

function restoreSearchableSelectClear(clear) {
    if (!(clear instanceof HTMLButtonElement) || !clear.classList.contains('searchable-select__clear')) return;

    // The modal observer also runs after child changes. Only repair the clear
    // control when necessary so it does not continuously trigger itself.
    if (clear.textContent !== '×' || clear.childElementCount > 0) {
        clear.replaceChildren('×');
    }
    clear.dataset.modalActionIconIgnore = 'true';
    clear.classList.remove(
        'admin-icon-button',
        'admin-modal-action-button',
        'admin-icon-button--accent',
        'admin-icon-button--danger',
        'mobile-table-header-action',
        'mobile-table-header-action--native-icon',
    );
    clear.removeAttribute('data-modal-action-icon');
    clear.removeAttribute('data-mobile-table-header-action');
    clear.removeAttribute('title');
}

function selectedOptionText(select) {
    const option = select.options[select.selectedIndex];

    if (option?.dataset.optionColumns && window.matchMedia('(max-width: 699px)').matches) {
        return groupOptionColumns(option.dataset.optionColumns, true)[0] || '';
    }

    return option?.textContent?.trim() || select.dataset.placeholder || '';
}

function searchHintValue(select) {
    const targetId = select.dataset.searchHintTarget;

    if (!targetId || searchableSelectHasValue(select)) {
        return '';
    }

    const target = document.getElementById(targetId);

    return target instanceof HTMLInputElement || target instanceof HTMLTextAreaElement
        ? target.value.trim()
        : '';
}

const searchableSelectOverflowHosts = new WeakMap();

function positionPhoneModalDropdown(wrapper) {
    if (wrapper.previousElementSibling?.matches('select[data-group-option-columns]')) wrapper.setAttribute('data-group-select', '');
    if (!wrapper.closest('.admin-modal') || !window.matchMedia('(max-width: 699px)').matches) return false;
    wrapper.setAttribute('data-phone-modal-select', '');
    const trigger = wrapper.querySelector('.searchable-select__search--trigger, .searchable-select__button');
    const panel = wrapper.querySelector('.searchable-select__panel');
    const list = wrapper.querySelector('.searchable-select__list');
    const body = wrapper.closest('.admin-modal__body');
    if (!trigger || !panel || !list || !body) return false;

    const viewport = window.visualViewport;
    const bodyRect = body.getBoundingClientRect();
    const triggerRect = trigger.getBoundingClientRect();
    const wrapperRect = wrapper.getBoundingClientRect();
    const scale = wrapperRect.width / wrapper.offsetWidth || 1;
    const bounds = {
        top: Math.max(viewport?.offsetTop || 0, bodyRect.top) + 8,
        bottom: Math.min((viewport?.offsetTop || 0) + (viewport?.height || window.innerHeight), bodyRect.bottom) - 8,
        left: Math.max(viewport?.offsetLeft || 0, bodyRect.left) + 8,
        right: Math.min((viewport?.offsetLeft || 0) + (viewport?.width || window.innerWidth), bodyRect.right) - 8,
    };
    const visibleTriggerRect = visibleMenuTrigger(triggerRect, bounds);
    const placement = containedGroupMenu(visibleTriggerRect, bounds, 240 * scale);
    const panelTop = placement.openAbove
        ? visibleTriggerRect.top - placement.gap - placement.height
        : visibleTriggerRect.bottom + placement.gap;
    // Stay inside the modal's scroll host: fixed descendants are unreliable
    // inside WebKit's filtered surfaces, and releasing overflow resets scrolling.
    Object.assign(panel.style, {
        position: 'absolute',
        left: `${(placement.left - wrapperRect.left) / scale}px`,
        right: 'auto',
        width: `${placement.width / scale}px`,
        maxWidth: `${placement.width / scale}px`,
        maxHeight: `${placement.height / scale}px`,
        top: `${(panelTop - wrapperRect.top) / scale}px`,
        bottom: 'auto',
    });
    list.style.maxHeight = `${Math.max(0, placement.height / scale - 2)}px`;
    return true;
}

let phoneModalDropdownFrame = null;
function schedulePhoneModalDropdownPosition(event) {
    if (event?.target instanceof Element && event.target.closest('.searchable-select__list')) return;
    if (phoneModalDropdownFrame !== null) return;
    phoneModalDropdownFrame = requestAnimationFrame(() => {
        phoneModalDropdownFrame = null;
        document.querySelectorAll('.admin-modal .searchable-select--open').forEach(wrapper => {
            if (!positionPhoneModalDropdown(wrapper)) resetOrganizationSettingsDropdownPosition(wrapper);
        });
    });
}
document.addEventListener('scroll', schedulePhoneModalDropdownPosition, { capture: true, passive: true });
window.addEventListener('resize', schedulePhoneModalDropdownPosition, { passive: true });
window.visualViewport?.addEventListener('resize', schedulePhoneModalDropdownPosition, { passive: true });
window.visualViewport?.addEventListener('scroll', schedulePhoneModalDropdownPosition, { passive: true });

function resetOrganizationSettingsDropdownPosition(wrapper) {
    const panel = wrapper.querySelector('.searchable-select__panel');
    const list = wrapper.querySelector('.searchable-select__list');

    ['position', 'top', 'right', 'bottom', 'left', 'width', 'max-width', 'max-height'].forEach((property) => {
        panel?.style.removeProperty(property);
    });
    list?.style.removeProperty('max-height');
    wrapper.removeAttribute('data-contained-settings-dropdown');
}

function positionOrganizationSettingsDropdown(wrapper) {
    const select = wrapper.previousElementSibling;
    const dialog = wrapper.closest('.admin-modal__dialog');
    const trigger = wrapper.querySelector('.searchable-select__search--trigger, .searchable-select__button');
    const panel = wrapper.querySelector('.searchable-select__panel');
    const list = wrapper.querySelector('.searchable-select__list');

    if (
        !(select instanceof HTMLSelectElement)
        || !select.matches('[data-organization-timezone-select], [data-organization-currency-select], [data-organization-gender-select]')
        || !wrapper.closest('[data-organization-settings-form]')
        || !(dialog instanceof HTMLElement)
        || !(trigger instanceof HTMLElement)
        || !(panel instanceof HTMLElement)
        || !(list instanceof HTMLElement)
    ) {
        return false;
    }

    const dialogRect = dialog.getBoundingClientRect();
    const triggerRect = trigger.getBoundingClientRect();
    const edgeInset = 12;
    const panelGap = 6;
    const desiredHeight = 208;
    const boundaryTop = Math.max(0, dialogRect.top) + edgeInset;
    const boundaryBottom = Math.min(window.innerHeight, dialogRect.bottom) - edgeInset;
    const availableBelow = Math.max(0, boundaryBottom - triggerRect.bottom - panelGap);
    const availableAbove = Math.max(0, triggerRect.top - boundaryTop - panelGap);
    const openAbove = availableBelow < desiredHeight && availableAbove > availableBelow;
    const availableHeight = Math.max(0, Math.floor(openAbove ? availableAbove : availableBelow));
    const panelHeight = Math.min(desiredHeight, availableHeight);

    panel.style.setProperty('position', 'fixed');
    panel.style.setProperty('left', `${Math.round(triggerRect.left)}px`);
    panel.style.setProperty('right', 'auto');
    panel.style.setProperty('width', `${Math.round(triggerRect.width)}px`);
    panel.style.setProperty('max-width', `${Math.round(triggerRect.width)}px`);
    panel.style.setProperty('max-height', `${panelHeight}px`);
    list.style.setProperty('max-height', `${Math.max(0, panelHeight - 2)}px`);

    if (openAbove) {
        panel.style.setProperty('top', 'auto');
        panel.style.setProperty('bottom', `${Math.round(window.innerHeight - triggerRect.top + panelGap)}px`);
    } else {
        panel.style.setProperty('top', `${Math.round(triggerRect.bottom + panelGap)}px`);
        panel.style.setProperty('bottom', 'auto');
    }

    wrapper.setAttribute('data-contained-settings-dropdown', openAbove ? 'above' : 'below');

    return true;
}

function releaseSearchableSelectOverflow(wrapper) {
    if (positionPhoneModalDropdown(wrapper)) {
        searchableSelectOverflowHosts.set(wrapper, []);
        schedulePhoneModalDropdownPosition();
        return;
    }
    if (searchableSelectOverflowHosts.has(wrapper)) {
        return;
    }

    if (positionOrganizationSettingsDropdown(wrapper)) {
        searchableSelectOverflowHosts.set(wrapper, []);

        return;
    }

    /* These compact menus already live in an overflow-visible hero. Releasing
       the application scroll host here removes its scrollbar and shifts the
       entire title panel while the menu opens. */
    if (wrapper.closest('[data-finance-dashboard-period-filters]')) {
        searchableSelectOverflowHosts.set(wrapper, []);

        return;
    }

    const hosts = [];
    let ancestor = wrapper.parentElement;

    while (ancestor && ancestor !== document.body && ancestor !== document.documentElement) {
        const styles = window.getComputedStyle(ancestor);
        const clipsDropdown = [styles.overflow, styles.overflowX, styles.overflowY]
            .some((value) => ['auto', 'clip', 'hidden', 'scroll'].includes(value));

        if (clipsDropdown) {
            const previousOverflow = ['overflow', 'overflow-x', 'overflow-y'].map((property) => ({
                property,
                value: ancestor.style.getPropertyValue(property),
                priority: ancestor.style.getPropertyPriority(property),
            }));

            hosts.push({ ancestor, previousOverflow });
            ancestor.setAttribute('data-searchable-select-overflow-released', 'true');
            ancestor.style.setProperty('overflow', 'visible', 'important');
            ancestor.style.setProperty('overflow-x', 'visible', 'important');
            ancestor.style.setProperty('overflow-y', 'visible', 'important');
        }

        ancestor = ancestor.parentElement;
    }

    searchableSelectOverflowHosts.set(wrapper, hosts);
}

function restoreSearchableSelectOverflow(wrapper) {
    const hosts = searchableSelectOverflowHosts.get(wrapper) || [];

    hosts.forEach(({ ancestor, previousOverflow }) => {
        if (ancestor.querySelector('.searchable-select--open')) {
            return;
        }

        previousOverflow.forEach(({ property, value, priority }) => {
            if (value) {
                ancestor.style.setProperty(property, value, priority);
            } else {
                ancestor.style.removeProperty(property);
            }
        });
        ancestor.removeAttribute('data-searchable-select-overflow-released');
    });

    searchableSelectOverflowHosts.delete(wrapper);
}

function closeSearchableSelect(wrapper) {
    wrapper.classList.remove('searchable-select--open');
    wrapper.querySelector('.searchable-select__panel')?.setAttribute('hidden', 'hidden');
    wrapper.querySelector('.searchable-select__button')?.setAttribute('aria-expanded', 'false');
    const search = wrapper.querySelector('.searchable-select__search--trigger');
    search?.setAttribute('aria-expanded', 'false');
    search?.removeAttribute('aria-activedescendant');
    wrapper.querySelectorAll('.searchable-select__option--highlighted').forEach((option) => {
        option.classList.remove('searchable-select__option--highlighted');
    });
    resetOrganizationSettingsDropdownPosition(wrapper);
    restoreSearchableSelectOverflow(wrapper);
}

function closeOtherSearchableSelects(currentWrapper) {
    document.querySelectorAll('.searchable-select--open').forEach((wrapper) => {
        if (wrapper !== currentWrapper) {
            closeSearchableSelect(wrapper);
        }
    });
}

function normalizeSearchableText(value) {
    return String(value ?? '')
        .trim()
        .replace(/\s+/gu, ' ')
        .replace(/[أإآٱ]/gu, 'ا')
        .replace(/ؤ/gu, 'و')
        .replace(/[ئى]/gu, 'ي')
        .replace(/ة/gu, 'ه')
        .replace(/ء/gu, '')
        .replace(/ـ/gu, '')
        .replace(/[\u064B-\u0652]/gu, '')
        .toLowerCase();
}

function removeOverflowingSearchableSelectOptions(select, list) {
    if (select.dataset.hideOverflowingOptions !== 'true' || list.clientWidth <= 0) {
        return 0;
    }

    let removedCount = 0;

    list.querySelectorAll('.searchable-select__option--columns').forEach((item) => {
        const name = item.querySelector('.searchable-select__option-name');
        const isSelected = item.dataset.value === select.value;

        if (!(name instanceof HTMLElement) || isSelected || name.scrollWidth <= name.clientWidth + 1) {
            return;
        }

        item.remove();
        removedCount += 1;
    });

    return removedCount;
}

function buildSearchableSelectOptions(select, list, query = '') {
    const normalizedQuery = normalizeSearchableText(query);
    const queryTokens = normalizedQuery.split(' ').filter(Boolean);
    const options = Array.from(select.options);
    const placeholderOption = searchableSelectPlaceholderOption(select);
    let visibleCount = 0;

    // Avoid replaceChildren(), which is unreliable on the older WebKit
    // versions still used by some managed iPads and Macs.
    while (list.firstChild) {
        list.removeChild(list.firstChild);
    }

    options.forEach((option) => {
        if (option.disabled || option.hidden) {
            return;
        }

        if (option === placeholderOption && select.dataset.hidePlaceholderOption !== 'false') {
            return;
        }

        const label = option.textContent.trim();
        const searchableText = normalizeSearchableText(`${label} ${option.dataset.search || ''}`);

        if (queryTokens.length > 0 && !queryTokens.every((token) => searchableText.includes(token))) {
            return;
        }

        const item = document.createElement('button');
        item.type = 'button';
        item.tabIndex = -1;
        item.className = 'searchable-select__option';
        item.id = `searchable-select-option-${Math.random().toString(36).slice(2)}`;
        item.classList.toggle('searchable-select__option--bold', option.dataset.optionBold === 'true');
        if (option.dataset.optionColumns !== undefined) {
            const columns = groupOptionColumns(option.dataset.optionColumns, window.matchMedia('(max-width: 699px)').matches);
            item.classList.add('searchable-select__option--group');
            item.style.setProperty('--group-option-columns', columns.length);
            columns.forEach((text) => {
                const cell = document.createElement('span');
                cell.className = 'searchable-select__group-cell';
                const label = document.createElement('span');
                label.textContent = text;
                label.title = text;
                cell.append(label);
                item.append(cell);
            });
        } else if (option.dataset.optionName !== undefined || option.dataset.optionNumber !== undefined) {
            item.classList.add('searchable-select__option--columns');

            const name = document.createElement('span');
            name.className = 'searchable-select__option-name';
            name.textContent = option.dataset.optionName || label || option.value;

            const number = document.createElement('span');
            number.className = 'searchable-select__option-number';

            if (option.dataset.optionPrefix !== undefined) {
                number.classList.add('searchable-select__option-number--split');

                const prefix = document.createElement('span');
                prefix.className = 'searchable-select__option-number-prefix';
                prefix.textContent = option.dataset.optionPrefix;

                const value = document.createElement('span');
                value.className = 'searchable-select__option-number-value';
                value.textContent = option.dataset.optionNumber || '';

                number.append(prefix, value);
            } else {
                number.textContent = option.dataset.optionNumber || '';
            }

            item.append(name, number);
        } else {
            item.textContent = label || option.value;
        }
        item.dataset.value = option.value;
        item.setAttribute('role', 'option');
        item.setAttribute('aria-selected', option.selected ? 'true' : 'false');

        if (option.value === '') {
            item.classList.add('searchable-select__option--placeholder');
        }

        // Safari can move focus away from the search input before dispatching
        // the option's click. Keep focus in the combobox until the selection is
        // committed so focusout cannot hide the option underneath the pointer.
        item.addEventListener('mousedown', (event) => event.preventDefault());

        item.addEventListener('click', () => {
            const selectionChanged = select.value !== option.value;

            if (select.dataset.financeCurrencyRequired === 'true' || select.dataset.searchSelectionRequired === 'true') {
                select.dataset.searchSelectionConfirmed = 'true';
            }

            if (select.dataset.deferClearAfterSelect === 'true' && selectionChanged) {
                select.dataset.clearSearchAfterSelectPending = 'true';

                if (select.id !== '') {
                    deferredSearchableSelectSelections.set(select.id, {
                        value: option.value,
                        label: option.textContent.trim(),
                        selectedAt: Date.now(),
                    });
                }
            } else {
                delete select.dataset.clearSearchAfterSelectPending;

                if (select.id !== '') {
                    deferredSearchableSelectSelections.delete(select.id);
                }
            }

            select.value = option.value;
            select.dispatchEvent(new Event('change', { bubbles: true }));
            select.searchableSelectSync?.(true);

            const currentWrapper = select.nextElementSibling;

            if (currentWrapper?.classList.contains('searchable-select')) {
                closeSearchableSelect(currentWrapper);
            }
        });

        list.appendChild(item);
        visibleCount += 1;
    });

    if (select.hasAttribute('data-group-option-columns') && !window.matchMedia('(max-width: 699px)').matches) {
        requestAnimationFrame(() => justifyGroupOptionColumns(list));
    }

    visibleCount -= removeOverflowingSearchableSelectOptions(select, list);

    if (visibleCount === 0) {
        const empty = document.createElement('div');
        empty.className = 'searchable-select__empty';
        empty.textContent = select.dataset.emptyText || 'No results';
        list.appendChild(empty);
    }
}

function justifyGroupOptionColumns(list) {
    const wrapper = list.closest('.searchable-select');

    if (!list.isConnected || !wrapper || wrapper.clientWidth === 0 || document.documentElement.dir !== 'rtl'
        || window.matchMedia('(max-width: 699px)').matches || !financeTextMeasureContext) return;
    const rows = Array.from(list.querySelectorAll('.searchable-select__option--group'));
    const select = wrapper.previousElementSibling;
    const updates = [];
    const measurements = new Map();
    const entryForLabel = label => {
        const style = window.getComputedStyle(label);
        const font = `${style.fontWeight} ${style.fontSize} ${style.fontFamily}`;
        const spacing = Number.parseFloat(style.letterSpacing) || 0;
        const measure = text => {
            const key = `${font}|${spacing}|${text}`;
            if (!measurements.has(key)) {
                financeTextMeasureContext.font = font;
                financeTextMeasureContext.direction = 'rtl';
                measurements.set(key, financeTextMeasureContext.measureText(text).width
                    + Math.max(0, Array.from(text).length - 1) * spacing);
            }
            return measurements.get(key);
        };
        return { label, measure, available: label.parentElement.clientWidth };
    };
    if (select?.dataset.equalOptionSpacing === 'true') {
        const columnCount = Math.max(1, ...rows.map(row => row.children.length));
        const listStyle = window.getComputedStyle(list);
        const panel = list.closest('.searchable-select__panel');
        const panelStyle = panel ? window.getComputedStyle(panel) : null;
        const listInlinePadding = (Number.parseFloat(listStyle.paddingInlineStart) || 0)
            + (Number.parseFloat(listStyle.paddingInlineEnd) || 0);
        const panelInlineBorder = (Number.parseFloat(panelStyle?.borderInlineStartWidth) || 0)
            + (Number.parseFloat(panelStyle?.borderInlineEndWidth) || 0);
        const rowWidth = stableGroupOptionRowWidth(wrapper.clientWidth, listInlinePadding, panelInlineBorder);
        const minimumGap = 16;
        // Search and selection can leave only one rendered option in the list.
        // Measure every native option so the selected group/course columns keep
        // one stable position instead of shifting with the chosen row's text.
        const allColumnValues = Array.from(select.options)
            .filter(option => !option.disabled && !option.hidden && option.dataset.optionColumns !== undefined)
            .map(option => groupOptionColumns(option.dataset.optionColumns, false));
        const columnEntries = Array.from({ length: columnCount }, (_, column) => rows
            .map(row => row.children[column]?.firstElementChild)
            .filter(Boolean)
            .map(entryForLabel));
        const selectedLabels = Array.from(wrapper.querySelectorAll('.searchable-select__selected-column > span'));
        const measurementEntries = Array.from({ length: columnCount }, (_, column) => (
            selectedLabels[column] ? entryForLabel(selectedLabels[column]) : columnEntries[column]?.[0]
        ));
        const naturalWidths = widestGroupOptionColumnWidths(
            allColumnValues,
            (value, column) => measurementEntries[column]?.measure(value) || 0,
        ).map(width => Math.ceil(width) + 2);
        const columnWidths = fitGroupOptionColumnWidths(
            naturalWidths,
            rowWidth,
            minimumGap,
        );
        const gridTemplate = columnWidths.map(width => `${width}px`).join(' ');

        rows.forEach(row => row.style.setProperty('--group-option-grid-template', gridTemplate));
        wrapper.style.setProperty('--group-option-grid-template', gridTemplate);
        columnEntries.forEach((entries, column) => {
            entries.forEach(({ label, measure }) => {
                const source = label.title;
                const width = columnWidths[column];

                label.textContent = financeKashidaPositions(source).length
                    ? fitGroupOptionText(source, width - 2, count => financeTextWithKashidas(source, count), measure)
                    : source;
                label.style.width = `${width}px`;
            });

            const selectedLabel = selectedLabels[column];

            if (selectedLabel) {
                const source = selectedLabel.title;
                const width = columnWidths[column];
                const measure = measurementEntries[column]?.measure;

                selectedLabel.textContent = measure && financeKashidaPositions(source).length
                    ? fitGroupOptionText(source, width - 2, count => financeTextWithKashidas(source, count), measure)
                    : source;
                selectedLabel.style.width = `${width}px`;
            }
        });
        return;
    }
    for (let column = 0; column < 3; column++) {
        const labels = rows.map(row => row.children[column]?.firstElementChild).filter(Boolean);
        if (!labels.length) continue;
        // Read styles and available widths together; apply text only after all
        // measurements so opening the menu does not force repeated layouts.
        const entries = labels.map(entryForLabel);
        const width = Math.min(
            Math.ceil(Math.max(...entries.map(entry => entry.measure(entry.label.title)))) + 2,
            ...entries.map(entry => entry.available),
        );
        entries.forEach(({ label, measure }) => {
            const source = label.title;
            const text = financeKashidaPositions(source).length
                ? fitGroupOptionText(source, width - 2, count => financeTextWithKashidas(source, count), measure)
                : source;
            updates.push({ label, text, width });
        });
    }
    updates.forEach(({ label, text, width }) => {
        label.textContent = text;
        label.style.width = `${width}px`;
    });
}

function searchableSelectOptionButtons(list) {
    return Array.from(list.querySelectorAll('.searchable-select__option'));
}

function scrollSearchableSelectToSelected(select, list, search) {
    if (select.dataset.scrollToSelected === 'false' || select.value === '') {
        return;
    }

    const options = searchableSelectOptionButtons(list);
    const selectedIndex = options.findIndex((option) => option.dataset.value === select.value);
    const selected = options[selectedIndex];

    if (!(selected instanceof HTMLButtonElement)) {
        return;
    }

    highlightSearchableSelectOption(list, search, selectedIndex);

    window.requestAnimationFrame(() => {
        const centeredOffset = selected.offsetTop - ((list.clientHeight - selected.offsetHeight) / 2);
        const maximumOffset = Math.max(0, list.scrollHeight - list.clientHeight);

        list.scrollTop = Math.min(maximumOffset, Math.max(0, centeredOffset));
    });
}

function highlightSearchableSelectOption(list, search, index) {
    const options = searchableSelectOptionButtons(list);

    if (options.length === 0) {
        search.removeAttribute('aria-activedescendant');

        return null;
    }

    const normalizedIndex = ((index % options.length) + options.length) % options.length;
    const highlighted = options[normalizedIndex];

    options.forEach((option) => {
        option.classList.toggle('searchable-select__option--highlighted', option === highlighted);
    });
    search.setAttribute('aria-activedescendant', highlighted.id);
    if (list.closest('[data-group-select]') && window.matchMedia('(max-width: 699px)').matches) {
        const itemRect = highlighted.getBoundingClientRect();
        const listRect = list.getBoundingClientRect();
        const scale = listRect.height / list.offsetHeight || 1;
        if (itemRect.top < listRect.top) list.scrollTop -= (listRect.top - itemRect.top) / scale;
        else if (itemRect.bottom > listRect.bottom) list.scrollTop += (itemRect.bottom - listRect.bottom) / scale;
    } else {
        highlighted.scrollIntoView({ block: 'nearest' });
    }

    return highlighted;
}

function focusNextInteractiveControl(current) {
    const root = current.closest('form') || document;
    const controls = Array.from(root.querySelectorAll('input, textarea, button, select, [tabindex]'))
        .filter((control) => control instanceof HTMLElement)
        .filter((control) => !control.matches(':disabled, [hidden], [tabindex="-1"]'))
        .filter((control) => !control.classList.contains('searchable-select__native'))
        .filter((control) => !control.classList.contains('searchable-select__clear'))
        .filter((control) => !control.closest('.searchable-select__panel'))
        .filter((control) => control.getClientRects().length > 0);
    const currentIndex = controls.indexOf(current);
    const next = currentIndex >= 0 ? controls[currentIndex + 1] : null;

    if (!(next instanceof HTMLElement)) {
        return false;
    }

    next.focus({ preventScroll: true });

    return true;
}

function transferMobileTableFilterCriterion(nativeControl, generatedControl) {
    if (!(nativeControl instanceof Element) || !(generatedControl instanceof Element)) return;

    if (nativeControl.classList.contains('mobile-table-filter-criterion')) {
        nativeControl.classList.remove('mobile-table-filter-criterion');
        generatedControl.classList.add('mobile-table-filter-criterion');
    }
}

function filterControlModel(control) {
    return Array.from(control.attributes || [])
        .find((attribute) => attribute.name.startsWith('wire:model'))?.value || '';
}

function cleanupDuplicateMobileTableFilterControls() {
    document.querySelectorAll('[data-mobile-table-filter-controls]').forEach((toolbar) => {
        const seenControls = new Set();

        Array.from(toolbar.children).forEach((control) => {
            const isNativeFilter = control instanceof HTMLSelectElement
                || (control instanceof HTMLInputElement && control.type === 'date');

            if (!isNativeFilter) return;

            const model = filterControlModel(control);
            const identity = model
                ? `${control.tagName}:${model}`
                : (control.id ? `${control.tagName}:#${control.id}` : '');

            if (!identity || !seenControls.has(identity)) {
                if (identity) seenControls.add(identity);

                return;
            }

            const generatedControl = control.nextElementSibling;
            if (
                generatedControl?.classList.contains('searchable-select')
                || generatedControl?.classList.contains('formatted-date-input')
            ) {
                if (generatedControl.classList.contains('searchable-select')) {
                    closeSearchableSelect(generatedControl);
                }
                generatedControl.remove();
            }

            control.remove();
        });
    });
}

function enhanceSearchableSelect(select) {
    if (
        !(select instanceof HTMLSelectElement)
        || select.multiple
        || select.dataset.searchable === 'false'
    ) {
        return;
    }

    const existingWrapper = select.nextElementSibling?.classList.contains('searchable-select')
        ? select.nextElementSibling
        : null;

    if (
        select.dataset.searchableBound === 'true'
        && select.dataset.searchableBindingVersion === SEARCHABLE_SELECT_BINDING_VERSION
        && existingWrapper
    ) {
        if (select.hasAttribute('data-group-option-columns')) existingWrapper.setAttribute('data-group-select', '');
        transferMobileTableFilterCriterion(select, existingWrapper);
        restoreSearchableSelectClear(existingWrapper.querySelector('.searchable-select__clear'));
        select.searchableSelectSync?.();

        return;
    }

    if (existingWrapper) {
        closeSearchableSelect(existingWrapper);
        existingWrapper.remove();
    }

    if (select.dataset.searchableBound === 'true') {
        delete select.dataset.searchableBound;
        delete select.dataset.searchableBindingVersion;
        select.classList.remove('searchable-select__native');
        delete select.searchableSelectSync;
    }

    select.dataset.searchableBound = 'true';
    select.dataset.searchableBindingVersion = SEARCHABLE_SELECT_BINDING_VERSION;
    select.classList.add('searchable-select__native');

    const wrapper = document.createElement('div');
    wrapper.className = 'searchable-select';
    if (select.hasAttribute('data-group-option-columns')) wrapper.setAttribute('data-group-select', '');
    wrapper.setAttribute('wire:ignore', '');

    const searchInputMode = select.dataset.searchInput !== 'false';
    const dropdownSearchEnabled = searchInputMode || select.dataset.dropdownSearch !== 'false';
    const openOnFocus = searchInputMode && select.dataset.openOnFocus !== 'false';
    const clearable = searchInputMode && select.dataset.clearable !== 'false';
    const financeCurrencyRequired = select.dataset.financeCurrencyRequired === 'true';
    const searchSelectionRequired = financeCurrencyRequired || select.dataset.searchSelectionRequired === 'true';
    const clearSearchAfterSelect = searchInputMode && select.dataset.clearSearchAfterSelect === 'true';
    const deferClearAfterSelect = clearSearchAfterSelect && select.dataset.deferClearAfterSelect === 'true';
    const showChevron = select.dataset.showChevron !== 'false';
    let searchSelectionConfirmed = searchSelectionRequired && select.value !== '';

    if (searchInputMode) {
        wrapper.classList.add('searchable-select--input');
        wrapper.classList.toggle('searchable-select--clearable', clearable);
    }

    let button = null;
    let label = null;
    let clear = null;
    let selectedColumns = null;

    if (!searchInputMode) {
        button = document.createElement('button');
        button.type = 'button';
        button.className = 'searchable-select__button';
        button.setAttribute('aria-haspopup', 'listbox');
        button.setAttribute('aria-expanded', 'false');

        label = document.createElement('span');
        label.className = 'searchable-select__value';

        button.append(label);

        if (showChevron) {
            button.append(createSearchableSelectChevron());
        }
    }

    const panel = document.createElement('div');
    panel.className = 'searchable-select__panel';
    panel.setAttribute('hidden', 'hidden');

    const search = document.createElement('input');
    search.type = 'search';
    search.className = 'searchable-select__search';
    const placeholderOption = searchableSelectPlaceholderOption(select);
    search.placeholder = select.classList.contains('finance-amount-input__currency')
        ? ''
        : ('searchPlaceholder' in select.dataset
            ? select.dataset.searchPlaceholder
            : (placeholderOption?.textContent?.trim() || 'Search...'));
    search.autocomplete = 'off';

    if (searchInputMode) {
        search.classList.add('searchable-select__search--trigger');
        search.setAttribute('role', 'combobox');
        search.setAttribute('aria-autocomplete', 'list');
        search.setAttribute('aria-expanded', 'false');
    }

    const list = document.createElement('div');
    list.className = 'searchable-select__list';
    list.setAttribute('role', 'listbox');

    if (searchInputMode) {
        panel.append(list);
        wrapper.append(search);

        if (select.hasAttribute('data-group-option-columns')) {
            selectedColumns = document.createElement('div');
            selectedColumns.className = 'searchable-select__selected-columns';
            selectedColumns.setAttribute('aria-hidden', 'true');
            selectedColumns.hidden = true;
            wrapper.append(selectedColumns);
        }

        if (showChevron) {
            wrapper.append(createSearchableSelectChevron(true));
        }

        if (clearable) {
            clear = document.createElement('button');
            clear.type = 'button';
            clear.className = 'searchable-select__clear';
            clear.setAttribute('aria-label', select.dataset.clearLabel || 'Clear selection');
            restoreSearchableSelectClear(clear);
            wrapper.append(clear);
        }

        wrapper.append(panel);
    } else {
        if (dropdownSearchEnabled) {
            panel.append(search, list);
        } else {
            panel.append(list);
        }

        wrapper.append(button, panel);
    }
    select.insertAdjacentElement('afterend', wrapper);
    transferMobileTableFilterCriterion(select, wrapper);

    let optionsSignature = '';

    const updateRequiredSelectionValidity = (valid) => {
        if (!searchSelectionRequired) {
            return;
        }

        wrapper.classList.toggle('searchable-select--invalid', !valid);
        search.setAttribute('aria-invalid', valid ? 'false' : 'true');
        select.setCustomValidity(valid ? '' : 'Please select an option from the list.');

        const form = select.closest('form');

        if (!form) {
            return;
        }

        const formIsInvalid = Boolean(form.querySelector('.searchable-select--invalid'));
        form.toggleAttribute('data-search-selection-invalid', formIsInvalid);

        if (financeCurrencyRequired) {
            form.toggleAttribute('data-finance-currency-invalid', formIsInvalid);
        }

        form.querySelectorAll('button[type="submit"], input[type="submit"], button[wire\\:click*="saveAndNew"]').forEach((control) => {
            if (!(control instanceof HTMLButtonElement || control instanceof HTMLInputElement)) {
                return;
            }

            if (formIsInvalid) {
                if (!control.disabled) {
                    control.dataset.financeCurrencyDisabled = 'true';
                    control.disabled = true;
                    control.classList.add('finance-currency-save-disabled');
                }

                return;
            }

            if (control.dataset.financeCurrencyDisabled === 'true') {
                control.disabled = false;
                control.classList.remove('finance-currency-save-disabled');
                delete control.dataset.financeCurrencyDisabled;
            }
        });
    };

    const sync = (force = false) => {
        search.disabled = select.disabled;

        if (searchInputMode) {
            const selectedOption = select.options[select.selectedIndex];
            const hasSelectedValue = searchableSelectHasValue(select);
            const deferredSelection = deferClearAfterSelect
                ? deferredSearchableSelectSelections.get(select.id)
                : null;
            const deferredClearIsPending = deferClearAfterSelect && (
                select.dataset.clearSearchAfterSelectPending === 'true'
                || deferredSelection?.value === select.value
            );
            const displaySelectedValue = hasSelectedValue && (!clearSearchAfterSelect || deferredClearIsPending);
            const nextValue = displaySelectedValue
                ? (deferredSelection?.value === select.value
                    ? deferredSelection.label
                    : selectedOptionText(select))
                : '';

            if ((force || document.activeElement !== search) && search.value !== nextValue) {
                search.value = nextValue;
            }

            const selectedColumnValues = displaySelectedValue && selectedOption?.dataset.optionColumns
                ? groupOptionColumns(selectedOption.dataset.optionColumns, window.matchMedia('(max-width: 699px)').matches)
                : [];
            const showSelectedColumns = selectedColumnValues.length > 1;

            if (selectedColumns) {
                const signature = selectedColumnValues.join('\u0000');

                if (selectedColumns.dataset.signature !== signature) {
                    selectedColumns.replaceChildren(...selectedColumnValues.map((text) => {
                        const cell = document.createElement('span');
                        cell.className = 'searchable-select__selected-column searchable-select__group-cell';
                        const label = document.createElement('span');
                        label.textContent = text;
                        label.title = text;
                        cell.append(label);

                        return cell;
                    }));
                    selectedColumns.dataset.signature = signature;
                }

                selectedColumns.hidden = !showSelectedColumns;
            }

            wrapper.classList.toggle('searchable-select--column-selection', showSelectedColumns);

            wrapper.classList.toggle(
                'searchable-select--selected',
                displaySelectedValue || search.value.trim() !== '',
            );
            wrapper.classList.toggle(
                'searchable-select--placeholder',
                !displaySelectedValue && search.value.trim() === '',
            );
            wrapper.classList.toggle(
                'searchable-select--bold-selection',
                displaySelectedValue && selectedOption?.dataset.optionBold === 'true',
            );

            if (searchSelectionRequired && document.activeElement !== search && select.value !== '' && search.value === nextValue) {
                searchSelectionConfirmed = true;
                updateRequiredSelectionValidity(true);
            }
        } else {
            wrapper.classList.toggle('searchable-select--selected', searchableSelectHasValue(select));
            wrapper.classList.toggle('searchable-select--placeholder', !searchableSelectHasValue(select));
            const nextLabel = selectedOptionText(select) || placeholderOption?.textContent?.trim() || 'Select';

            if (label.textContent !== nextLabel) {
                label.textContent = nextLabel;
            }
        }

        const nextOptionsSignature = (select.hasAttribute('data-group-option-columns') ? String(window.matchMedia('(max-width: 699px)').matches) : '') + Array.from(select.options)
            .map((option) => `${option.value}\u0000${option.textContent}\u0000${option.dataset.search || ''}\u0000${option.dataset.optionColumns || ''}\u0000${option.dataset.optionName || ''}\u0000${option.dataset.optionPrefix || ''}\u0000${option.dataset.optionNumber || ''}\u0000${option.dataset.optionBold || ''}\u0000${option.disabled}\u0000${option.hidden}\u0000${option.selected}`)
            .join('\u0001');

        if (force || nextOptionsSignature !== optionsSignature) {
            optionsSignature = nextOptionsSignature;
            buildSearchableSelectOptions(select, list, search.value);
        }
    };

    select.searchableSelectSync = sync;
    sync();

    const openSearchableOptions = () => {
        const wasOpen = wrapper.classList.contains('searchable-select--open');
        closeOtherSearchableSelects(wrapper);
        wrapper.classList.add('searchable-select--open');
        releaseSearchableSelectOverflow(wrapper);
        panel.removeAttribute('hidden');
        button?.setAttribute('aria-expanded', 'true');
        search.setAttribute('aria-expanded', 'true');

        if (!wasOpen) {
            buildSearchableSelectOptions(select, list, search.value);
            scrollSearchableSelectToSelected(select, list, search);
        }
    };

    const handleSearchableSelectKeydown = (event) => {
        if (['ArrowDown', 'ArrowUp'].includes(event.key)) {
            event.preventDefault();
            event.stopPropagation();
            openSearchableOptions();

            const options = searchableSelectOptionButtons(list);
            const currentIndex = options.findIndex((option) => option.classList.contains('searchable-select__option--highlighted'));
            const nextIndex = event.key === 'ArrowDown'
                ? (currentIndex < 0 ? 0 : currentIndex + 1)
                : (currentIndex < 0 ? options.length - 1 : currentIndex - 1);

            highlightSearchableSelectOption(list, search, nextIndex);

            return;
        }

        if (!['Enter', 'Tab'].includes(event.key) || event.shiftKey) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();

        const selectOnEnter = select.dataset.selectSingleResultOnEnter === 'true' && event.key === 'Enter';
        const options = selectOnEnter && search.value.trim() ? searchableSelectOptionButtons(list) : [];
        const highlighted = list.querySelector('.searchable-select__option--highlighted')
            ?? (options.length === 1 ? options[0] : null);

        if (highlighted instanceof HTMLButtonElement) {
            highlighted.click();
            if (selectOnEnter) return;
        } else {
            closeSearchableSelect(wrapper);
        }

        window.requestAnimationFrame(() => {
            if (select.dataset.saveAndNewOnKeydown === 'true' && searchableSelectHasValue(select)) {
                const action = select.closest('form')?.querySelector('[data-create-and-new-action]');

                if (action instanceof HTMLButtonElement && search.dataset.saveAndNewPending !== 'true') {
                    search.dataset.saveAndNewPending = 'true';
                    action.click();

                    window.setTimeout(() => {
                        delete search.dataset.saveAndNewPending;
                    }, 1000);
                }

                return;
            }

            if (
                select.dataset.focusNextSearchableOnTab
                && focusSearchableSelectById(select.dataset.focusNextSearchableOnTab)
            ) {
                return;
            }

            focusNextInteractiveControl(searchInputMode ? search : button);
        });
    };

    search.addEventListener('keydown', handleSearchableSelectKeydown);

    if (searchInputMode) {
        if (clear) {
            clear.addEventListener('pointerdown', (event) => {
                event.stopPropagation();
                suppressSearchableSelectOpen();
            });

            clear.addEventListener('mousedown', (event) => {
                event.preventDefault();
                event.stopPropagation();
                suppressSearchableSelectOpen();
            });

            clear.addEventListener('click', (event) => {
                event.preventDefault();
                event.stopPropagation();
                suppressSearchableSelectOpen();

                select.value = searchableSelectPlaceholderValue(select);
                search.value = '';
                select.dispatchEvent(new Event('change', { bubbles: true }));
                sync(true);
                closeSearchableSelect(wrapper);
                clear.blur();
            });
        }

        search.addEventListener('focus', () => {
            if (searchableSelectOpenIsSuppressed()) {
                closeSearchableSelect(wrapper);
                search.blur();

                return;
            }

            if (!openOnFocus) {
                return;
            }

            closeOtherSearchableSelects(wrapper);
            wrapper.classList.add('searchable-select--open');
            releaseSearchableSelectOverflow(wrapper);
            panel.removeAttribute('hidden');
            search.setAttribute('aria-expanded', 'true');
            if (!search.value.trim()) search.value = searchHintValue(select);
            buildSearchableSelectOptions(select, list, searchableSelectHasValue(select) ? '' : search.value);
            scrollSearchableSelectToSelected(select, list, search);
            requestAnimationFrame(() => search.select());
        });

        search.addEventListener('input', () => {
            if (searchSelectionRequired) searchSelectionConfirmed = false;
            if (!select.isConnected || !wrapper.isConnected || select.disabled) return;
            wrapper.classList.remove('searchable-select--column-selection');
            const hasQuery = search.value.trim() !== '';
            wrapper.classList.toggle('searchable-select--selected', hasQuery || searchableSelectHasValue(select));

            if (!hasQuery) {
                if (!clearable) {
                    sync(true);
                    buildSearchableSelectOptions(select, list, '');

                    return;
                }

                const placeholderValue = searchableSelectPlaceholderValue(select);

                if (select.value !== placeholderValue) {
                    select.value = placeholderValue;
                    select.dispatchEvent(new Event('change', { bubbles: true }));
                }

                if (openOnFocus && document.activeElement === search) {
                    closeOtherSearchableSelects(wrapper);
                    wrapper.classList.add('searchable-select--open');
                    releaseSearchableSelectOverflow(wrapper);
                    panel.removeAttribute('hidden');
                    search.setAttribute('aria-expanded', 'true');
                    buildSearchableSelectOptions(select, list, '');
                } else {
                    closeSearchableSelect(wrapper);
                    search.setAttribute('aria-expanded', 'false');
                }

                return;
            }

            closeOtherSearchableSelects(wrapper);
            wrapper.classList.add('searchable-select--open');
            releaseSearchableSelectOverflow(wrapper);
            panel.removeAttribute('hidden');
            search.setAttribute('aria-expanded', 'true');
            buildSearchableSelectOptions(select, list, search.value);
        });

        wrapper.addEventListener('focusout', (event) => {
            if (event.relatedTarget instanceof Node && wrapper.contains(event.relatedTarget)) {
                return;
            }

            // WebKit frequently reports a null relatedTarget for taps inside
            // the option list. Deferring the close lets that tap finish first.
            window.setTimeout(() => {
                if (document.activeElement instanceof Node && wrapper.contains(document.activeElement)) {
                    return;
                }

                if (searchSelectionRequired) {
                    const selectedOption = select.options[select.selectedIndex];
                    const selectedLabel = selectedOption?.value ? selectedOption.textContent.trim() : '';
                    const valid = searchSelectionConfirmed
                        && select.value !== ''
                        && search.value.trim() === selectedLabel;

                    updateRequiredSelectionValidity(valid);
                }

                closeSearchableSelect(wrapper);
                search.setAttribute('aria-expanded', 'false');
            }, 0);
        });

    } else {
        button.addEventListener('click', () => {
            const willOpen = !wrapper.classList.contains('searchable-select--open');
            closeOtherSearchableSelects(wrapper);

            wrapper.classList.toggle('searchable-select--open', willOpen);
            if (willOpen) {
                releaseSearchableSelectOverflow(wrapper);
            } else {
                restoreSearchableSelectOverflow(wrapper);
            }
            button.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
            panel.toggleAttribute('hidden', !willOpen);

            if (willOpen) {
                search.value = searchHintValue(select);
                buildSearchableSelectOptions(select, list, search.value);
                scrollSearchableSelectToSelected(select, list, search);

                if (dropdownSearchEnabled) {
                    requestAnimationFrame(() => search.focus());
                }
            }
        });

        search.addEventListener('input', () => {
            if (select.isConnected && wrapper.isConnected && !select.disabled) {
                buildSearchableSelectOptions(select, list, search.value);
            }
        });
        button.addEventListener('keydown', (event) => {
            if (!['ArrowDown', 'ArrowUp'].includes(event.key)) {
                return;
            }

            if (!wrapper.classList.contains('searchable-select--open')) {
                search.value = searchHintValue(select);
            }

            if (!dropdownSearchEnabled) {
                handleSearchableSelectKeydown(event);
                window.requestAnimationFrame(() => {
                    list.querySelector('.searchable-select__option--highlighted')?.focus();
                });

                return;
            }

            handleSearchableSelectKeydown(event);
            window.requestAnimationFrame(() => search.focus());
        });
        list.addEventListener('keydown', (event) => {
            if (dropdownSearchEnabled || !['ArrowDown', 'ArrowUp', 'Enter', 'Tab'].includes(event.key)) {
                return;
            }

            handleSearchableSelectKeydown(event);

            if (['ArrowDown', 'ArrowUp'].includes(event.key)) {
                window.requestAnimationFrame(() => {
                    list.querySelector('.searchable-select__option--highlighted')?.focus();
                });
            }
        });
    }

    select.addEventListener('change', () => {
        if (searchSelectionRequired && select.dataset.searchSelectionConfirmed === 'true') {
            searchSelectionConfirmed = select.value !== '';
            delete select.dataset.searchSelectionConfirmed;
            updateRequiredSelectionValidity(searchSelectionConfirmed);
        }

        sync();
    });
}

function cleanupOrphanedSearchableSelects() {
    cleanupDuplicateMobileTableFilterControls();

    document.querySelectorAll('.searchable-select').forEach((wrapper) => {
        const select = wrapper.previousElementSibling;

        if (!(select instanceof HTMLSelectElement) || select.nextElementSibling !== wrapper) {
            closeSearchableSelect(wrapper);
            wrapper.remove();
        }
    });
}

function initializeSearchableSelects() {
    cleanupOrphanedSearchableSelects();
    document.querySelectorAll('select').forEach(enhanceSearchableSelect);
}

let searchableSelectInitializationTimer = null;

function scheduleSearchableSelectInitialization() {
    if (searchableSelectInitializationTimer) {
        window.clearTimeout(searchableSelectInitializationTimer);
    }

    window.requestAnimationFrame(() => {
        initializeSearchableSelects();
    });

    searchableSelectInitializationTimer = window.setTimeout(() => {
        searchableSelectInitializationTimer = null;
        initializeSearchableSelects();
    }, 160);
}

window.initializeSearchableSelects = initializeSearchableSelects;

window.matchMedia('(max-width: 699px)').addEventListener('change', () => {
    document.querySelectorAll('select[data-group-option-columns]').forEach(select => select.searchableSelectSync?.(true));
});

function focusSearchableSelectById(selectId) {
    if (typeof selectId !== 'string' || selectId === '') {
        return false;
    }

    const select = document.getElementById(selectId);

    if (!(select instanceof HTMLSelectElement)) {
        return false;
    }

    enhanceSearchableSelect(select);
    select.searchableSelectSync?.(true);

    const input = select.nextElementSibling?.querySelector('.searchable-select__search--trigger');

    if (!(input instanceof HTMLInputElement)) {
        return false;
    }

    input.focus({ preventScroll: true });

    return true;
}

function focusSearchableSelect(event) {
    const selectId = event?.detail?.id;

    window.requestAnimationFrame(() => focusSearchableSelectById(selectId));
    window.setTimeout(() => focusSearchableSelectById(selectId), 180);
}

window.addEventListener('focus-searchable-select', focusSearchableSelect);

function clearStudentProgressSearchAfterProfileLoaded(event) {
    const detail = Array.isArray(event) ? event[0] : event?.detail ?? event;
    const selectId = detail?.selectId || 'student-progress-student';
    const select = document.getElementById(selectId);

    if (!(select instanceof HTMLSelectElement) || select.dataset.deferClearAfterSelect !== 'true') {
        return;
    }

    const pendingSelection = deferredSearchableSelectSelections.get(selectId);
    const remainingVisibleTime = pendingSelection
        ? Math.max(0, STUDENT_PROGRESS_SELECTION_MINIMUM_VISIBLE_MS - (Date.now() - pendingSelection.selectedAt))
        : 0;

    window.setTimeout(() => {
        window.requestAnimationFrame(() => {
            window.requestAnimationFrame(() => {
                const currentSelect = document.getElementById(selectId);
                const currentPendingSelection = deferredSearchableSelectSelections.get(selectId);

                if (
                    !(currentSelect instanceof HTMLSelectElement)
                    || currentSelect.dataset.deferClearAfterSelect !== 'true'
                    || (pendingSelection && currentPendingSelection !== pendingSelection)
                ) {
                    return;
                }

                deferredSearchableSelectSelections.delete(selectId);
                delete currentSelect.dataset.clearSearchAfterSelectPending;
                currentSelect.searchableSelectSync?.(true);

                const wrapper = currentSelect.nextElementSibling;
                if (wrapper?.classList.contains('searchable-select')) {
                    closeSearchableSelect(wrapper);
                }
            });
        });
    }, remainingVisibleTime);
}

window.addEventListener('student-progress-profile-loaded', clearStudentProgressSearchAfterProfileLoaded);

document.addEventListener('livewire:init', () => {
    window.Livewire?.on?.('student-progress-profile-loaded', clearStudentProgressSearchAfterProfileLoaded);
});

function revealSidebarNavigationGroup(event) {
    const groupKey = String(event?.detail?.key ?? '');

    if (groupKey === '') {
        return;
    }

    const reveal = () => {
        const group = Array.from(document.querySelectorAll('[data-sidebar-navigation-group]'))
            .find((candidate) => candidate.dataset.sidebarNavigationGroup === groupKey);

        if (!(group instanceof HTMLDetailsElement)) {
            return false;
        }

        group.open = true;
        group.scrollIntoView({ behavior: 'smooth', block: 'center' });

        const titleInput = group.querySelector('[data-sidebar-navigation-group-title]');

        if (titleInput instanceof HTMLInputElement) {
            titleInput.focus({ preventScroll: true });
            titleInput.select();
        }

        return true;
    };

    window.requestAnimationFrame(reveal);
    window.setTimeout(reveal, 180);
}

window.addEventListener('sidebar-navigation-group-added', revealSidebarNavigationGroup);

function assessmentQuickScoreStudentNameInput() {
    const select = document.getElementById('assessment-student-entry');

    if (!(select instanceof HTMLSelectElement)) {
        return null;
    }

    enhanceSearchableSelect(select);
    select.searchableSelectSync?.(true);

    const wrapper = select.nextElementSibling;
    const input = wrapper?.classList.contains('searchable-select')
        ? wrapper.querySelector('.searchable-select__search--trigger')
        : null;

    return input instanceof HTMLInputElement ? input : null;
}

function focusAssessmentQuickScoreStudentName() {
    const input = assessmentQuickScoreStudentNameInput();

    if (!input) {
        return null;
    }

    input.focus({ preventScroll: true });
    input.select();

    return input;
}

function scheduleAssessmentQuickScoreStudentFocus() {
    let firstInput = null;

    window.requestAnimationFrame(() => {
        firstInput = focusAssessmentQuickScoreStudentName();
    });

    // Livewire's searchable-select morph recovery runs on a short timer. If
    // that recovery replaced the focused input, restore focus to the rebuilt
    // student-name control without stealing it after a deliberate user click.
    window.setTimeout(() => {
        const activeElement = document.activeElement;
        const mayRestoreFocus = !activeElement
            || activeElement === document.body
            || activeElement === firstInput
            || activeElement?.id === 'assessment-student-score';
        const focusNeedsRestoring = firstInput === null
            || !firstInput.isConnected
            || activeElement !== firstInput;

        if (mayRestoreFocus && focusNeedsRestoring) {
            focusAssessmentQuickScoreStudentName();
        }
    }, 180);
}

window.scheduleAssessmentQuickScoreStudentFocus = scheduleAssessmentQuickScoreStudentFocus;
window.addEventListener('assessment-quick-score-saved', scheduleAssessmentQuickScoreStudentFocus);

document.addEventListener('click', (event) => {
    if (!(event.target instanceof Element) || event.target.closest('.searchable-select')) {
        return;
    }

    document.querySelectorAll('.searchable-select--open').forEach(closeSearchableSelect);
});

document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
        document.querySelectorAll('.searchable-select--open').forEach(closeSearchableSelect);
    }
});

document.addEventListener('DOMContentLoaded', initializeSearchableSelects);
document.addEventListener('livewire:navigated', initializeSearchableSelects);
document.addEventListener('livewire:initialized', () => {
    scheduleSearchableSelectInitialization();

    window.Livewire?.hook('morph.updated', ({ el }) => {
        if (
            el instanceof HTMLSelectElement
            || el.matches?.('.searchable-select')
            || el.querySelector?.('select')
        ) {
            scheduleSearchableSelectInitialization();
        }
    });

    window.Livewire?.hook('morph.added', ({ el }) => {
        if (el instanceof HTMLSelectElement || el.querySelector?.('select')) {
            scheduleSearchableSelectInitialization();
        }
    });
});

const mobileScrollableTableCellSelector = [
    '.overflow-x-auto > table > tbody > tr > td',
    '.overflow-x-auto > table > tfoot > tr > td',
    '.table-scroll-region > table > tbody > tr > td',
    '.table-scroll-region > table > tfoot > tr > td',
    '.responsive-records-desktop > table > tbody > tr > td',
    '.responsive-records-desktop > table > tfoot > tr > td',
].join(', ');

let mobileScrollableTableTextFrame = null;

function enhanceMobileScrollableTableText() {
    mobileScrollableTableTextFrame = null;

    if (!window.matchMedia('(max-width: 699px)').matches) {
        return;
    }

    document.querySelectorAll(mobileScrollableTableCellSelector).forEach((cell) => {
        // Pure text cells need a real box for a two-line WebKit clamp. Leave
        // structured cells alone so badges, actions, and custom layouts keep
        // their component-specific behavior.
        if (cell.children.length > 0) {
            return;
        }

        Array.from(cell.childNodes).forEach((node) => {
            if (node.nodeType !== Node.TEXT_NODE || !node.textContent?.trim()) {
                return;
            }

            const value = document.createElement('span');
            value.className = 'mobile-scroll-table-value';
            node.before(value);
            value.append(node);
        });
    });
}

function scheduleMobileScrollableTableTextEnhancement() {
    if (mobileScrollableTableTextFrame !== null) {
        window.cancelAnimationFrame(mobileScrollableTableTextFrame);
    }

    mobileScrollableTableTextFrame = window.requestAnimationFrame(enhanceMobileScrollableTableText);
}

document.addEventListener('DOMContentLoaded', scheduleMobileScrollableTableTextEnhancement);
document.addEventListener('livewire:navigated', scheduleMobileScrollableTableTextEnhancement);
window.addEventListener('resize', scheduleMobileScrollableTableTextEnhancement, { passive: true });
document.addEventListener('livewire:initialized', () => {
    window.Livewire?.hook('morph.updated', scheduleMobileScrollableTableTextEnhancement);
    window.Livewire?.hook('morph.added', scheduleMobileScrollableTableTextEnhancement);
});

const singleRowActionControlSelector = 'a[href], button, input[type="button"], input[type="submit"]';
const singleRowActionInteractiveSelector = 'a, button, input, select, textarea, summary, label, [contenteditable="true"], [role="button"], [role="link"], [wire\\:click]';
let singleRowActionFrame = null;
let singleRowActionListenersBound = false;

function clearSingleRowAction(row) {
    row.querySelectorAll('.single-row-action__control').forEach((control) => {
        control.classList.remove('single-row-action__control');
    });
    row.removeAttribute('data-single-row-action');

    if (row.dataset.singleRowActionAddedTabindex === 'true') {
        row.removeAttribute('tabindex');
        delete row.dataset.singleRowActionAddedTabindex;
    }

    if (row.dataset.singleRowActionAddedLabel === 'true') {
        row.removeAttribute('aria-label');
        delete row.dataset.singleRowActionAddedLabel;
    }
}

function singleRowActionIsAvailable(action) {
    if (
        !(action instanceof HTMLElement)
        || action.matches(':disabled, [aria-disabled="true"]')
        || action.closest('[hidden], [aria-hidden="true"]')
    ) {
        return false;
    }

    const style = window.getComputedStyle(action);

    return style.display !== 'none' && style.visibility !== 'hidden';
}

function tableActionColumnIndex(table) {
    const headerCells = Array.from(table.tHead?.rows?.[0]?.cells ?? []);

    return headerCells.findIndex((cell) => cell.classList.contains('admin-actions-column'));
}

function singleRowActionIsDelete(action) {
    const wireAction = action.getAttribute('wire:click')?.trim() ?? '';
    const label = [
        action.getAttribute('aria-label'),
        action.getAttribute('title'),
        action.textContent,
    ].filter(Boolean).join(' ');
    const hasDestructiveDataAttribute = Array.from(action.attributes).some((attribute) => (
        attribute.name.startsWith('data-') && /(?:delete|remove)/.test(attribute.name)
    ));

    return hasDestructiveDataAttribute
        || /^(?:\$wire\.)?(?:delete|destroy|remove)\b/i.test(wireAction)
        || /\b(?:delete|destroy|remove)\b/i.test(label)
        || /حذف|إزالة|ازالة/.test(label);
}

function clearSingleRowActionColumnWidths(table) {
    table.querySelectorAll('.single-row-action__visible-header').forEach((cell) => {
        cell.classList.remove('single-row-action__visible-header');
        cell.style.removeProperty('--single-row-action-column-width');
    });
    table.querySelectorAll(':scope > colgroup > .single-row-action__visible-column').forEach((column) => {
        column.classList.remove('single-row-action__visible-column');
        column.style.removeProperty('--single-row-action-column-width');
    });
}

function redistributeSingleRowActionColumnWidth(table, headerCells, actionColumnIndex) {
    if (!recordTableHasExplicitColumnLayout(table)) return;

    const tableWidth = table.getBoundingClientRect().width;
    const columnWidths = headerCells.map((cell) => cell.getBoundingClientRect().width);
    const visibleColumnIndexes = headerCells.flatMap((cell, index) => (
        index !== actionColumnIndex && window.getComputedStyle(cell).display !== 'none' ? [index] : []
    ));
    const flexibleColumnIndexes = visibleColumnIndexes.filter((index) => (
        !headerCells[index].matches('[data-table-number-column], .table-cell-compact')
    ));
    const fixedWidth = visibleColumnIndexes
        .filter((index) => !flexibleColumnIndexes.includes(index))
        .reduce((total, index) => total + columnWidths[index], 0);
    const measuredFlexibleWidth = flexibleColumnIndexes
        .reduce((total, index) => total + columnWidths[index], 0);
    const availableFlexibleWidth = tableWidth - fixedWidth;

    if (
        tableWidth <= 0
        || flexibleColumnIndexes.length === 0
        || measuredFlexibleWidth <= 0
        || availableFlexibleWidth <= 0
    ) return;

    const colgroupColumns = Array.from(table.querySelectorAll(':scope > colgroup > col'));
    const widthScale = availableFlexibleWidth / measuredFlexibleWidth;

    flexibleColumnIndexes.forEach((index) => {
        const width = `${(columnWidths[index] * widthScale / tableWidth) * 100}%`;
        const header = headerCells[index];
        const column = colgroupColumns[index];

        header.classList.add('single-row-action__visible-header');
        header.style.setProperty('--single-row-action-column-width', width);

        if (column instanceof HTMLTableColElement) {
            column.classList.add('single-row-action__visible-column');
            column.style.setProperty('--single-row-action-column-width', width);
        }
    });
}

function enhanceSingleActionTableRows() {
    singleRowActionFrame = null;
    const replacesButtonsWithRows = window.matchMedia('(min-width: 700px)').matches;

    document.querySelectorAll('table').forEach((table) => {
        if (table.closest('.balanced-table-measure-host')) return;

        table.classList.remove('table--single-row-actions');
        table.querySelectorAll('.single-row-action__header, .single-row-action__cell').forEach((cell) => {
            cell.classList.remove('single-row-action__header', 'single-row-action__cell');
        });
        table.querySelectorAll(':scope > colgroup > .single-row-action__column').forEach((column) => {
            column.classList.remove('single-row-action__column');
        });
        clearSingleRowActionColumnWidths(table);

        if (!replacesButtonsWithRows) return;

        const markedActionColumnIndex = tableActionColumnIndex(table);
        const headerCells = Array.from(table.tHead?.rows?.[0]?.cells ?? []);
        const actionCells = [];
        const keepsSingleActionsVisible = table.closest('.settings-admin-page') !== null;
        let hasSingleActionRow = false;
        let hasAnyAction = false;
        let hasVisibleAction = false;

        Array.from(table.tBodies).flatMap((body) => Array.from(body.rows)).forEach((row) => {
            clearSingleRowAction(row);

            const fallbackCell = row.cells[row.cells.length - 1];
            const actionCell = markedActionColumnIndex >= 0
                ? row.cells[markedActionColumnIndex]
                : fallbackCell?.querySelector('.admin-icon-button, .pill-link, [data-open-action]')
                    ? fallbackCell
                    : null;

            if (!(actionCell instanceof HTMLTableCellElement)) return;

            actionCells.push(actionCell);

            const actions = Array.from(actionCell.querySelectorAll(singleRowActionControlSelector))
                .filter(singleRowActionIsAvailable);

            hasAnyAction ||= actions.length > 0;

            if (actions.length !== 1) {
                hasVisibleAction ||= actions.length > 1;

                return;
            }

            const action = actions[0];

            if (keepsSingleActionsVisible) {
                hasVisibleAction = true;

                return;
            }

            if (action.hasAttribute('data-keep-visible-table-action')) {
                hasVisibleAction = true;

                return;
            }

            if (singleRowActionIsDelete(action)) {
                hasVisibleAction = true;

                return;
            }

            hasSingleActionRow = true;
            const label = action.getAttribute('aria-label')
                || action.getAttribute('title')
                || action.textContent?.trim()
                || '';

            row.setAttribute('data-single-row-action', '');
            action.classList.add('single-row-action__control');

            if (!row.hasAttribute('tabindex')) {
                row.tabIndex = 0;
                row.dataset.singleRowActionAddedTabindex = 'true';
            }

            if (label && !row.hasAttribute('aria-label')) {
                row.setAttribute('aria-label', label);
                row.dataset.singleRowActionAddedLabel = 'true';
            }
        });

        if (hasVisibleAction) {
            table.querySelectorAll('tbody > tr[data-single-row-action]').forEach(clearSingleRowAction);
        }

        if (markedActionColumnIndex >= 0 && !hasVisibleAction && (hasSingleActionRow || !hasAnyAction)) {
            redistributeSingleRowActionColumnWidth(table, headerCells, markedActionColumnIndex);
            table.classList.add('table--single-row-actions');
            headerCells[markedActionColumnIndex]?.classList.add('single-row-action__header');
            actionCells.forEach((cell) => cell.classList.add('single-row-action__cell'));
            table.querySelector(`:scope > colgroup > :nth-child(${markedActionColumnIndex + 1})`)
                ?.classList.add('single-row-action__column');
        }
    });
}

function scheduleSingleActionTableRows() {
    if (singleRowActionFrame !== null) {
        window.cancelAnimationFrame(singleRowActionFrame);
    }

    singleRowActionFrame = window.requestAnimationFrame(enhanceSingleActionTableRows);
}

function singleActionRowFromEvent(event) {
    if (!(event.target instanceof Element)) return null;

    const row = event.target.closest('tr[data-single-row-action]');

    if (!(row instanceof HTMLTableRowElement)) return null;

    const nestedControl = event.target.closest(singleRowActionInteractiveSelector);

    return nestedControl && nestedControl !== row ? null : row;
}

function activateSingleActionRow(row) {
    const action = row.querySelector('.single-row-action__control');

    if (
        !(action instanceof HTMLElement)
        || action.matches(':disabled, [aria-disabled="true"]')
        || action.closest('[hidden], [aria-hidden="true"]')
    ) return;

    action.click();
}

function bindSingleActionTableRowListeners() {
    if (singleRowActionListenersBound) return;

    singleRowActionListenersBound = true;

    document.addEventListener('click', (event) => {
        const row = singleActionRowFromEvent(event);

        if (!row || window.getSelection()?.toString()) return;

        activateSingleActionRow(row);
    });

    document.addEventListener('keydown', (event) => {
        if (!['Enter', ' '].includes(event.key)) return;

        const row = singleActionRowFromEvent(event);

        if (!row || event.target !== row) return;

        event.preventDefault();
        activateSingleActionRow(row);
    });
}

function initializeSingleActionTableRows() {
    bindSingleActionTableRowListeners();

    if (singleRowActionFrame !== null) {
        window.cancelAnimationFrame(singleRowActionFrame);
        singleRowActionFrame = null;
    }

    enhanceSingleActionTableRows();
}

document.addEventListener('DOMContentLoaded', initializeSingleActionTableRows);
document.addEventListener('livewire:navigated', initializeSingleActionTableRows);
window.addEventListener('resize', scheduleSingleActionTableRows, { passive: true });
document.addEventListener('livewire:initialized', () => {
    window.Livewire?.hook('morph.updated', scheduleSingleActionTableRows);
    window.Livewire?.hook('morph.added', scheduleSingleActionTableRows);
});

const balancedRecordTableSelector = [
    '.surface-table table',
    '.settings-admin-page table.min-w-full:not(.curriculum-subject-resource-grid):not(.settings-academic-year-table)',
].join(', ');

let balancedRecordTableFrame = null;

function clearBalancedRecordTableColumns(table) {
    table.classList.remove('table-content--balanced');
    delete table.dataset.balancedColumnContainerWidth;
    table.querySelectorAll(':scope > thead > tr:first-child > :is(th, td)').forEach((cell) => {
        cell.style.removeProperty('--balanced-column-width');
    });
}

function recordTableRowsForHeightSync(table) {
    return Array.from(table.tBodies).flatMap((body) => Array.from(body.rows)).filter((row) => {
        const cells = Array.from(row.cells);

        return cells.length > 0
            && !row.hidden
            && window.getComputedStyle(row).display !== 'none'
            && !(cells.length === 1 && cells[0].colSpan > 1);
    });
}

function synchronizeRecordTableRowHeights() {
    document.querySelectorAll('.app-main table').forEach((table) => {
        const rows = recordTableRowsForHeightSync(table);

        rows.forEach((row) => row.style.removeProperty('height'));

        // The phone calendar is intentionally a stack of content-sized cards.
        // Its add/edit form is naturally taller than saved events, so applying
        // the shared table-row equalizer would make every event card form-sized.
        if (table.closest('[data-course-calendar-entry-table]') && window.matchMedia('(max-width: 640px)').matches) {
            return;
        }

        if (rows.length < 2 || table.getBoundingClientRect().width <= 0) {
            return;
        }

        const tallestRowHeight = Math.max(...rows.map((row) => row.getBoundingClientRect().height));

        if (tallestRowHeight <= 0) {
            return;
        }

        rows.forEach((row) => row.style.setProperty('height', `${Math.ceil(tallestRowHeight)}px`));
    });
}

function recordTableHasExplicitColumnLayout(table) {
    if (
        table.querySelector(':scope > colgroup')
        || (table.closest('[data-student-progress-enrollments]') && window.matchMedia('(min-width: 700px)').matches)
        || table.matches('.attendance-scan-list__table, .attendance-days-table, .attendance-records-table, .assessment-index-table, .assessment-results-data-table, .financial-transactions-table, .student-notes-table, [data-curriculum-subject-resource-grid]')
    ) {
        return true;
    }

    return !table.classList.contains('table-content--balanced')
        && window.getComputedStyle(table).tableLayout === 'fixed';
}

function recordTableHasCompleteBalancedColumns(table, headerCells) {
    return table.classList.contains('table-content--balanced')
        && table.dataset.balancedColumnContainerWidth
        && headerCells.every((cell) => cell.style.getPropertyValue('--balanced-column-width') !== '');
}

function preserveOrClearBalancedRecordTableColumns(table, headerCells, availableWidth) {
    const previousContainerWidth = Number.parseFloat(table.dataset.balancedColumnContainerWidth ?? '');
    const containerWidthIsStable = availableWidth <= 0
        || (Number.isFinite(previousContainerWidth) && Math.abs(previousContainerWidth - availableWidth) <= 1);

    if (!recordTableHasCompleteBalancedColumns(table, headerCells) || !containerWidthIsStable) {
        clearBalancedRecordTableColumns(table);
    }
}

function measureRecordTableColumns(table, columnCount) {
    const host = document.createElement('div');
    const clone = table.cloneNode(true);
    const widths = Array.from({ length: columnCount }, () => 0);

    host.className = 'surface-table balanced-table-measure-host';
    clone.classList.remove('table-content--balanced');
    clone.classList.add('table-content--measuring');
    clone.removeAttribute('id');
    clone.querySelectorAll('[id]').forEach((element) => element.removeAttribute('id'));
    clone.querySelectorAll(':scope > thead > tr:first-child > :is(th, td)').forEach((cell) => {
        cell.style.removeProperty('--balanced-column-width');
    });
    host.append(clone);
    document.body.append(host);

    Array.from(clone.rows).forEach((row) => {
        const cells = Array.from(row.cells);

        if (cells.length !== columnCount || cells.some((cell) => cell.colSpan !== 1)) {
            return;
        }

        cells.forEach((cell, index) => {
            widths[index] = Math.max(widths[index], Math.ceil(cell.getBoundingClientRect().width));
        });
    });

    host.remove();

    return widths;
}

function synchronizeBalancedRecordTableColumns() {
    balancedRecordTableFrame = null;

    document.querySelectorAll(balancedRecordTableSelector).forEach((table) => {
        const headerCells = Array.from(table.querySelectorAll(':scope > thead > tr:first-child > :is(th, td)'));
        const availableWidth = table.parentElement?.clientWidth ?? 0;

        if (
            headerCells.length < 2
            || availableWidth <= 0
            || headerCells.some((cell) => cell.colSpan !== 1)
        ) {
            preserveOrClearBalancedRecordTableColumns(table, headerCells, availableWidth);

            return;
        }

        if (recordTableHasExplicitColumnLayout(table)) {
            clearBalancedRecordTableColumns(table);

            return;
        }

        const measuredWidths = measureRecordTableColumns(table, headerCells.length);
        const compactNumberColumnWidth = Number.parseFloat(window.getComputedStyle(document.documentElement).fontSize) * 3.5;
        const compactColumnIndexes = new Set(headerCells.flatMap((cell, index) => (
            cell.matches('[data-table-number-column], [data-juz-progress-spacer]') ? [index] : []
        )));
        const hiddenColumnIndexes = new Set(headerCells.flatMap((cell, index) => (
            window.getComputedStyle(cell).display === 'none' ? [index] : []
        )));
        const baseWidths = measuredWidths.map((width, index) => (
            hiddenColumnIndexes.has(index)
                ? 0
                : compactColumnIndexes.has(index)
                    ? Math.min(width, compactNumberColumnWidth)
                    : width
        ));
        const measuredTotal = baseWidths.reduce((total, width) => total + width, 0);
        const flexibleColumnCount = headerCells.length - compactColumnIndexes.size - hiddenColumnIndexes.size;

        if (!measuredTotal || measuredTotal > availableWidth || flexibleColumnCount < 1) {
            preserveOrClearBalancedRecordTableColumns(table, headerCells, availableWidth);

            return;
        }

        const sharedFreeWidth = (availableWidth - measuredTotal) / flexibleColumnCount;
        const balancedWidths = baseWidths.map((width, index) => (
            hiddenColumnIndexes.has(index) || compactColumnIndexes.has(index) ? width : width + sharedFreeWidth
        ));

        headerCells.forEach((cell, index) => {
            cell.style.setProperty('--balanced-column-width', `${(balancedWidths[index] / availableWidth) * 100}%`);
        });
        table.dataset.balancedColumnContainerWidth = String(availableWidth);
        table.classList.add('table-content--balanced');
    });

    synchronizeRecordTableRowHeights();
}

function scheduleBalancedRecordTableColumnSync() {
    if (balancedRecordTableFrame !== null) {
        window.cancelAnimationFrame(balancedRecordTableFrame);
    }

    balancedRecordTableFrame = window.requestAnimationFrame(synchronizeBalancedRecordTableColumns);
}

document.addEventListener('DOMContentLoaded', scheduleBalancedRecordTableColumnSync);
document.addEventListener('livewire:navigated', scheduleBalancedRecordTableColumnSync);
window.addEventListener('resize', scheduleBalancedRecordTableColumnSync, { passive: true });
document.fonts?.ready.then(scheduleBalancedRecordTableColumnSync);
document.addEventListener('livewire:initialized', () => {
    window.Livewire?.hook('commit', ({ succeed }) => {
        succeed(() => {
            window.requestAnimationFrame(scheduleBalancedRecordTableColumnSync);
        });
    });

    window.Livewire?.hook('morph.updated', ({ el }) => {
        if (
            el.matches?.(balancedRecordTableSelector)
            || el.querySelector?.(balancedRecordTableSelector)
            || el.closest?.('.app-main table')
        ) {
            scheduleBalancedRecordTableColumnSync();
        }
    });

    window.Livewire?.hook('morph.added', ({ el }) => {
        if (
            el.matches?.(balancedRecordTableSelector)
            || el.querySelector?.(balancedRecordTableSelector)
            || el.closest?.('.app-main table')
        ) {
            scheduleBalancedRecordTableColumnSync();
        }
    });
});

let tableStatusChipWidthFrame = null;
const statusChipTextMeasureCanvas = document.createElement('canvas');
const statusChipTextMeasureContext = statusChipTextMeasureCanvas.getContext('2d');
const statusChipRoomyLabelWidthThreshold = 5.5;

function synchronizeStatusChipRoominess() {
    document.querySelectorAll('.status-chip:not([data-juz-progress-status])').forEach((chip) => {
        const label = chip.textContent?.trim().replace(/\s+/g, ' ') ?? '';
        const styles = window.getComputedStyle(chip);
        const fontSize = Number.parseFloat(styles.fontSize || '0');

        if (!statusChipTextMeasureContext || !label || fontSize <= 0) {
            chip.classList.remove('status-chip--roomy');

            return;
        }

        statusChipTextMeasureContext.font = styles.font;
        const labelWidth = statusChipTextMeasureContext.measureText(label).width;

        chip.classList.toggle('status-chip--roomy', labelWidth >= fontSize * statusChipRoomyLabelWidthThreshold);
    });
}

function clearUniformTableStatusChipWidth(table) {
    table.removeAttribute('data-uniform-status-chips');
    table.style.removeProperty('--table-status-chip-width');
}

function visibleTableStatusChips(table) {
    return Array.from(table.querySelectorAll(':scope > tbody .status-chip:not([data-juz-progress-status]), :scope > tfoot .status-chip:not([data-juz-progress-status])')).filter((chip) => (
        chip.closest('table') === table
        && chip.getClientRects().length > 0
        && window.getComputedStyle(chip).display !== 'none'
    ));
}

function tableCellAvailableInlineSize(cell) {
    const styles = window.getComputedStyle(cell);
    const inlinePadding = Number.parseFloat(styles.paddingInlineStart || '0')
        + Number.parseFloat(styles.paddingInlineEnd || '0');

    return Math.max(0, cell.clientWidth - inlinePadding);
}

function synchronizeTableStatusChipWidths() {
    tableStatusChipWidthFrame = null;
    synchronizeStatusChipRoominess();

    document.querySelectorAll('.app-main table').forEach((table) => {
        clearUniformTableStatusChipWidth(table);

        const chips = visibleTableStatusChips(table);

        if (chips.length < 2) {
            return;
        }

        const widestChipWidth = Math.ceil(Math.max(...chips.map((chip) => chip.getBoundingClientRect().width)));
        const everyCellCanFitWidestChip = chips.every((chip) => {
            const cell = chip.closest('td, th');

            return cell instanceof HTMLTableCellElement
                && tableCellAvailableInlineSize(cell) + 0.5 >= widestChipWidth;
        });

        if (widestChipWidth <= 0 || !everyCellCanFitWidestChip) {
            return;
        }

        table.style.setProperty('--table-status-chip-width', `${widestChipWidth}px`);
        table.setAttribute('data-uniform-status-chips', '');
    });
}

function scheduleTableStatusChipWidthSync() {
    if (tableStatusChipWidthFrame !== null) {
        window.cancelAnimationFrame(tableStatusChipWidthFrame);
    }

    tableStatusChipWidthFrame = window.requestAnimationFrame(synchronizeTableStatusChipWidths);
}

document.addEventListener('DOMContentLoaded', scheduleTableStatusChipWidthSync);
document.addEventListener('livewire:navigated', scheduleTableStatusChipWidthSync);
window.addEventListener('resize', scheduleTableStatusChipWidthSync, { passive: true });
document.fonts?.ready.then(scheduleTableStatusChipWidthSync);
document.addEventListener('livewire:initialized', () => {
    window.Livewire?.hook('commit', ({ succeed }) => {
        succeed(() => {
            window.requestAnimationFrame(scheduleTableStatusChipWidthSync);
        });
    });

    window.Livewire?.hook('morph.updated', ({ el }) => {
        if (el.matches?.('.status-chip, .app-main table') || el.querySelector?.('.status-chip, .app-main table')) {
            scheduleTableStatusChipWidthSync();
        }
    });

    window.Livewire?.hook('morph.added', ({ el }) => {
        if (el.matches?.('.status-chip, .app-main table') || el.querySelector?.('.status-chip, .app-main table')) {
            scheduleTableStatusChipWidthSync();
        }
    });
});

const financeKashida = '\u0640';
const financeNonConnectingLetters = new Set(['ء', 'ا', 'أ', 'إ', 'آ', 'ؤ', 'د', 'ذ', 'ر', 'ز', 'و', 'ة', 'ى']);
const financeArabicLetterPattern = /[\u0621-\u063A\u0641-\u064A\u066E-\u06D3]/u;
const financeTextMeasureCanvas = document.createElement('canvas');
const financeTextMeasureContext = financeTextMeasureCanvas.getContext('2d');
let financialTransactionTypographyFrame = null;

function measureFinancialText(element, text = element.textContent?.trim() ?? '') {
    if (!financeTextMeasureContext || !text) {
        return 0;
    }

    const styles = window.getComputedStyle(element);
    const letterSpacing = Number.parseFloat(styles.letterSpacing);

    financeTextMeasureContext.font = styles.font;
    financeTextMeasureContext.fontKerning = 'normal';

    return financeTextMeasureContext.measureText(text).width
        + (Number.isFinite(letterSpacing) ? Math.max(0, Array.from(text).length - 1) * letterSpacing : 0);
}

function financeKashidaPositions(text) {
    const characters = Array.from(text);
    const positions = [];

    for (let index = 0; index < characters.length - 1; index += 1) {
        const current = characters[index];
        const next = characters[index + 1];

        if (
            financeArabicLetterPattern.test(current)
            && financeArabicLetterPattern.test(next)
            && !financeNonConnectingLetters.has(current)
        ) {
            positions.push(index);
        }
    }

    return positions;
}

function financeTextWithKashidas(text, count) {
    const characters = Array.from(text);
    const positions = financeKashidaPositions(text);

    if (!positions.length || count < 1) {
        return text;
    }

    const additions = new Map();

    for (let index = 0; index < count; index += 1) {
        const position = positions[index % positions.length];

        additions.set(position, (additions.get(position) ?? 0) + 1);
    }

    return characters.map((character, index) => (
        character + financeKashida.repeat(additions.get(index) ?? 0)
    )).join('');
}

let assessmentStatusTypographyFrame = null;

function synchronizeAssessmentStatusTypography() {
    assessmentStatusTypographyFrame = null;

    document.querySelectorAll('.assessment-results-data-table').forEach((table) => {
        const labels = Array.from(table.querySelectorAll('[data-assessment-status-label]'));

        if (!labels.length || table.getBoundingClientRect().width < 1) {
            return;
        }

        labels.forEach((label) => {
            const source = label.dataset.assessmentStatusSource
                ?? label.textContent?.replaceAll(financeKashida, '').trim()
                ?? '';

            label.dataset.assessmentStatusSource = source;
            label.textContent = source;
            label.style.removeProperty('width');
        });

        const absentLabel = labels.find((label) => label.dataset.assessmentStatus === 'absent');
        const targetLabel = absentLabel ?? labels[0];
        const targetText = targetLabel.dataset.assessmentStatusTarget
            ?? absentLabel?.dataset.assessmentStatusSource
            ?? '';
        const targetWidth = measureFinancialNaturalShapedLabel(targetLabel, targetText);

        targetLabel.textContent = targetLabel.dataset.assessmentStatusSource ?? '';

        labels
            .filter((label) => label.dataset.assessmentStatus !== 'absent')
            .forEach((label) => justifyFinanceLabelToWidth(label, targetWidth));

        if (absentLabel) {
            absentLabel.style.width = `${targetWidth}px`;
        }
    });
}

function scheduleAssessmentStatusTypographySync() {
    if (assessmentStatusTypographyFrame !== null) {
        window.cancelAnimationFrame(assessmentStatusTypographyFrame);
    }

    assessmentStatusTypographyFrame = window.requestAnimationFrame(synchronizeAssessmentStatusTypography);
}

document.addEventListener('DOMContentLoaded', scheduleAssessmentStatusTypographySync);
document.addEventListener('livewire:navigated', scheduleAssessmentStatusTypographySync);
window.addEventListener('resize', scheduleAssessmentStatusTypographySync, { passive: true });
document.fonts?.ready.then(scheduleAssessmentStatusTypographySync);
document.addEventListener('livewire:initialized', () => {
    window.Livewire?.hook('morph.updated', ({ el }) => {
        if (el.matches?.('.assessment-results-data-table') || el.querySelector?.('.assessment-results-data-table')) {
            scheduleAssessmentStatusTypographySync();
        }
    });

    window.Livewire?.hook('morph.added', ({ el }) => {
        if (el.matches?.('.assessment-results-data-table') || el.querySelector?.('.assessment-results-data-table')) {
            scheduleAssessmentStatusTypographySync();
        }
    });
});

function justifyDuplicateWarningTip(tooltip) {
    if (tooltip.dir !== 'rtl' || !financeTextMeasureContext) return;
    const sentence = tooltip.querySelector('[data-duplicate-tip-message]');
    const instruction = tooltip.querySelector('[data-duplicate-tip-action]');
    if (!sentence || !instruction) return;

    const source = instruction.dataset.duplicateTipSource ?? instruction.textContent.trim();
    instruction.dataset.duplicateTipSource = source;
    instruction.textContent = source;
    instruction.style.width = '';

    // Match the longest rendered line when the warning wraps on a small screen.
    const range = document.createRange();
    range.selectNodeContents(sentence);
    const scale = sentence.getBoundingClientRect().width / sentence.offsetWidth || 1;
    const width = Math.max(0, ...Array.from(range.getClientRects(), rect => rect.width / scale));
    if (!width) return;

    const style = window.getComputedStyle(instruction);
    financeTextMeasureContext.font = `${style.fontWeight} ${style.fontSize} ${style.fontFamily}`;
    financeTextMeasureContext.direction = 'rtl';
    const spacing = Number.parseFloat(style.letterSpacing) || 0;
    const measure = text => financeTextMeasureContext.measureText(text).width
        + Math.max(0, Array.from(text).length - 1) * spacing;
    instruction.textContent = fitGroupOptionText(source, width, count => financeTextWithKashidas(source, count), measure);
    instruction.style.width = `${Math.ceil(width)}px`;
}

window.justifyDuplicateWarningTip = (tooltip) => {
    // Alpine's x-show reveals teleported elements on its next animation frame;
    // $nextTick alone can still measure display:none and return a zero width.
    requestAnimationFrame(() => requestAnimationFrame(() => {
        if (tooltip.isConnected && tooltip.getClientRects().length) {
            justifyDuplicateWarningTip(tooltip);
            document.fonts.ready.then(() => {
                if (tooltip.isConnected && tooltip.getClientRects().length) justifyDuplicateWarningTip(tooltip);
            });
        }
    }));
};

function measureFinancialShapedLabel(element, text) {
    element.textContent = text;

    const range = document.createRange();

    range.selectNodeContents(element);

    return range.getBoundingClientRect().width;
}

function measureFinancialNaturalShapedLabel(element, text) {
    const previousWidth = element.style.width;
    const previousMaxWidth = element.style.maxWidth;
    const previousOverflow = element.style.overflow;

    element.style.width = 'max-content';
    element.style.maxWidth = 'none';
    element.style.overflow = 'visible';

    const width = measureFinancialShapedLabel(element, text);

    element.style.width = previousWidth;
    element.style.maxWidth = previousMaxWidth;
    element.style.overflow = previousOverflow;

    return width;
}

function justifyFinanceLabelToWidth(element, targetWidth) {
    const source = element.dataset.financeKashidaSource
        ?? element.textContent?.replaceAll(financeKashida, '').trim()
        ?? '';

    element.dataset.financeKashidaSource = source;
    element.textContent = source;
    delete element.dataset.financeKashidaApplied;

    if (!source || !financeKashidaPositions(source).length) {
        return;
    }

    const sourceWidth = measureFinancialShapedLabel(element, source);

    if (sourceWidth >= targetWidth - 0.5) {
        element.style.width = `${targetWidth}px`;

        return;
    }

    let justifiedText = financeTextWithKashidas(source, 1);
    let bestDifference = Math.abs(targetWidth - measureFinancialShapedLabel(element, justifiedText));

    for (let count = 2; count <= 48; count += 1) {
        const candidate = financeTextWithKashidas(source, count);
        const candidateWidth = measureFinancialShapedLabel(element, candidate);
        const difference = Math.abs(targetWidth - candidateWidth);

        if (difference <= bestDifference) {
            justifiedText = candidate;
            bestDifference = difference;
        }

        if (candidateWidth >= targetWidth) {
            break;
        }
    }

    element.textContent = justifiedText;
    element.dataset.financeKashidaApplied = 'true';
    element.style.width = `${targetWidth}px`;
}

function measureFinancialSpacingContent(element) {
    const children = Array.from(element.querySelectorAll('.finance-transaction-primary, .finance-transaction-secondary'));

    if (children.length) {
        return Math.max(...children.map((child) => measureFinancialText(
            child,
            child.getAttribute('aria-label') ?? child.textContent?.trim() ?? '',
        )));
    }

    return measureFinancialText(element);
}

function synchronizeFinancialTransactionTypography() {
    financialTransactionTypographyFrame = null;

    document.querySelectorAll('.financial-transactions-table').forEach((table) => {
        if (table.getBoundingClientRect().width < 1) {
            return;
        }

        ['fund', 'type', 'reference'].forEach((group) => {
            const labels = Array.from(table.querySelectorAll(`[data-finance-kashida-label="${group}"]`));

            labels.forEach((label) => {
                const source = label.dataset.financeKashidaSource
                    ?? label.textContent?.replaceAll(financeKashida, '').trim()
                    ?? '';

                label.dataset.financeKashidaSource = source;
                label.textContent = source;
                delete label.dataset.financeKashidaApplied;
                label.style.removeProperty('width');
            });

            const targetWidth = group === 'reference'
                ? Math.max(
                    0,
                    ...Array.from(table.querySelectorAll('[data-finance-spacing-content="reference"]'))
                        .map((element) => measureFinancialSpacingContent(element)),
                )
                : Math.max(
                    0,
                    ...(group === 'fund'
                        ? labels.filter((label) => !label.hasAttribute('data-finance-kashida-target'))
                        : labels
                    ).map((label) => measureFinancialNaturalShapedLabel(
                        label,
                        label.dataset.financeKashidaSource ?? '',
                    )),
                );

            const targets = group === 'fund' || group === 'reference'
                ? labels.filter((label) => label.hasAttribute('data-finance-kashida-target'))
                : labels;

            targets.forEach((label) => justifyFinanceLabelToWidth(label, targetWidth));
        });

        const spacingColumns = ['reference', 'fund', 'type'];
        const tableWidth = table.parentElement?.clientWidth || table.getBoundingClientRect().width;
        const contentWidths = spacingColumns.map((columnName) => Math.max(
            0,
            ...Array.from(table.querySelectorAll(`[data-finance-spacing-content="${columnName}"]`))
                .map((element) => measureFinancialSpacingContent(element)),
        ));
        const dateToReferenceGaps = Array.from(table.tBodies[0]?.rows ?? []).map((row) => {
            const date = row.querySelector('[data-finance-transaction-datetime]');
            const reference = row.querySelector('[data-finance-spacing-content="reference"]');

            if (!date || !reference) {
                return 0;
            }

            const dateBounds = date.getBoundingClientRect();
            const referenceBounds = reference.getBoundingClientRect();

            return document.documentElement.dir === 'rtl'
                ? dateBounds.left - referenceBounds.right
                : referenceBounds.left - dateBounds.right;
        }).filter((gap) => gap > 0).sort((left, right) => left - right);
        const equalGap = dateToReferenceGaps.length
            ? dateToReferenceGaps[Math.floor(dateToReferenceGaps.length / 2)]
            : 0;
        const spacingWidths = contentWidths.map((width) => width + equalGap);
        const fixedColumns = Array.from(table.querySelectorAll('[data-finance-fixed-percent]'));
        const fixedColumnsWidth = fixedColumns.reduce(
            (total, column) => total + tableWidth * (Number.parseFloat(column.dataset.financeFixedPercent) / 100),
            0,
        );
        const leftAvailableWidth = tableWidth
            - fixedColumnsWidth
            - spacingWidths.reduce((total, width) => total + width, 0);
        const leftColumns = Array.from(table.querySelectorAll('[data-finance-left-column]'));
        const leftWeightTotal = leftColumns.reduce(
            (total, column) => total + Number.parseFloat(column.dataset.financeLeftWeight),
            0,
        );

        fixedColumns.forEach((column) => {
            column.dataset.financeFallbackWidth ??= column.style.width;
        });
        leftColumns.forEach((column) => {
            column.dataset.financeFallbackWidth ??= column.style.width;
        });

        spacingColumns.forEach((columnName, index) => {
            const column = table.querySelector(`[data-finance-spacing-column="${columnName}"]`);

            if (!column) {
                return;
            }

            column.dataset.financeFallbackWidth ??= column.style.width;

            if (
                !window.matchMedia('(min-width: 1024px)').matches
                || equalGap < 12
                || leftAvailableWidth < tableWidth * 0.28
            ) {
                table.style.removeProperty('width');
                table.style.removeProperty('min-width');
                column.style.width = column.dataset.financeFallbackWidth;
                fixedColumns.forEach((fixedColumn) => {
                    fixedColumn.style.width = fixedColumn.dataset.financeFallbackWidth;
                });
                leftColumns.forEach((leftColumn) => {
                    leftColumn.style.width = leftColumn.dataset.financeFallbackWidth;
                });

                return;
            }

            table.style.width = '100%';
            table.style.minWidth = '0';
            column.style.width = `${spacingWidths[index]}px`;
        });

        if (
            window.matchMedia('(min-width: 1024px)').matches
            && equalGap >= 12
            && leftAvailableWidth >= tableWidth * 0.28
        ) {
            fixedColumns.forEach((column) => {
                column.style.width = `${tableWidth * (Number.parseFloat(column.dataset.financeFixedPercent) / 100)}px`;
            });
            leftColumns.forEach((column) => {
                column.style.width = `${leftAvailableWidth * (Number.parseFloat(column.dataset.financeLeftWeight) / leftWeightTotal)}px`;
            });
            table.querySelectorAll('[data-finance-width-transfer-to]').forEach((sourceColumn) => {
                const targetColumn = table.querySelector(
                    `[data-finance-width-transfer-target="${sourceColumn.dataset.financeWidthTransferTo}"]`,
                );
                const sourceWidth = Number.parseFloat(sourceColumn.style.width);
                const targetWidth = Number.parseFloat(targetColumn?.style.width ?? '');
                const transferPercent = Number.parseFloat(sourceColumn.dataset.financeWidthTransferPercent);

                if (! targetColumn || ! Number.isFinite(sourceWidth) || ! Number.isFinite(targetWidth) || ! Number.isFinite(transferPercent)) {
                    return;
                }

                const transferredWidth = sourceWidth * (transferPercent / 100);

                sourceColumn.style.width = `${sourceWidth - transferredWidth}px`;
                targetColumn.style.width = `${targetWidth + transferredWidth}px`;
            });
        }
    });
}

function scheduleFinancialTransactionTypographySync() {
    if (financialTransactionTypographyFrame !== null) {
        window.cancelAnimationFrame(financialTransactionTypographyFrame);
    }

    financialTransactionTypographyFrame = window.requestAnimationFrame(synchronizeFinancialTransactionTypography);
}

document.addEventListener('DOMContentLoaded', scheduleFinancialTransactionTypographySync);
document.addEventListener('livewire:navigated', scheduleFinancialTransactionTypographySync);
window.addEventListener('resize', scheduleFinancialTransactionTypographySync, { passive: true });
document.fonts?.ready.then(scheduleFinancialTransactionTypographySync);
document.addEventListener('livewire:initialized', () => {
    window.Livewire?.hook('morph.updated', ({ el }) => {
        if (el.matches?.('[data-financial-transactions-table]') || el.querySelector?.('[data-financial-transactions-table]')) {
            scheduleFinancialTransactionTypographySync();
        }
    });

    window.Livewire?.hook('morph.added', ({ el }) => {
        if (el.matches?.('[data-financial-transactions-table]') || el.querySelector?.('[data-financial-transactions-table]')) {
            scheduleFinancialTransactionTypographySync();
        }
    });
});

let appLogoPeriodTypographyFrame = null;

function measureAppLogoText(element) {
    const range = document.createRange();

    range.selectNodeContents(element);

    return range.getBoundingClientRect().width;
}

function synchronizeAppLogoPeriodTypography() {
    appLogoPeriodTypographyFrame = null;

    document.querySelectorAll('[data-app-logo-period-lockup]').forEach((lockup) => {
        const title = lockup.querySelector('[data-app-logo-period-title]');
        const target = lockup.querySelector('[data-app-logo-period-target]') ?? title;
        const subtitle = lockup.querySelector('[data-app-logo-period-subtitle]');

        if (! title || ! subtitle || lockup.getBoundingClientRect().width < 1) {
            return;
        }

        const source = subtitle.dataset.appLogoPeriodSource
            ?? subtitle.getAttribute('aria-label')
            ?? subtitle.textContent?.replaceAll(financeKashida, '').trim()
            ?? '';

        subtitle.dataset.appLogoPeriodSource = source;
        subtitle.textContent = source;
        subtitle.style.removeProperty('font-size');
        subtitle.style.removeProperty('width');

        const targetWidth = measureAppLogoText(target);
        let sourceWidth = measureAppLogoText(subtitle);

        if (! source || targetWidth < 1 || sourceWidth < 1) {
            return;
        }

        if (sourceWidth > targetWidth) {
            const naturalFontSize = Number.parseFloat(window.getComputedStyle(subtitle).fontSize);
            const fittedFontSize = naturalFontSize * (targetWidth / sourceWidth) * 0.965;

            subtitle.style.fontSize = String(fittedFontSize) + 'px';
            sourceWidth = measureAppLogoText(subtitle);
        }

        let justifiedText = source;
        let bestDifference = Math.abs(targetWidth - sourceWidth);

        for (let count = 1; count <= 96 && financeKashidaPositions(source).length; count += 1) {
            const candidate = financeTextWithKashidas(source, count);

            subtitle.textContent = candidate;

            const candidateWidth = measureAppLogoText(subtitle);
            const difference = Math.abs(targetWidth - candidateWidth);

            if (difference <= bestDifference) {
                justifiedText = candidate;
                bestDifference = difference;
            }

            if (candidateWidth >= targetWidth) {
                break;
            }
        }

        subtitle.textContent = justifiedText;
        subtitle.style.width = `${targetWidth}px`;
    });
}

function scheduleAppLogoPeriodTypographySync() {
    if (appLogoPeriodTypographyFrame !== null) {
        window.cancelAnimationFrame(appLogoPeriodTypographyFrame);
    }

    appLogoPeriodTypographyFrame = window.requestAnimationFrame(synchronizeAppLogoPeriodTypography);
}

document.addEventListener('DOMContentLoaded', scheduleAppLogoPeriodTypographySync);
document.addEventListener('livewire:navigated', scheduleAppLogoPeriodTypographySync);
window.addEventListener('resize', scheduleAppLogoPeriodTypographySync, { passive: true });
document.fonts?.ready.then(scheduleAppLogoPeriodTypographySync);
document.addEventListener('livewire:initialized', () => {
    window.Livewire?.hook('morph.updated', ({ el }) => {
        if (el.matches?.('[data-app-logo-period-lockup]') || el.querySelector?.('[data-app-logo-period-lockup]')) {
            scheduleAppLogoPeriodTypographySync();
        }
    });

    window.Livewire?.hook('morph.added', ({ el }) => {
        if (el.matches?.('[data-app-logo-period-lockup]') || el.querySelector?.('[data-app-logo-period-lockup]')) {
            scheduleAppLogoPeriodTypographySync();
        }
    });
});

const searchableSelectObserver = new MutationObserver((mutations) => {
    const shouldInitialize = mutations.some((mutation) => {
        if (mutation.target instanceof HTMLSelectElement) {
            return true;
        }

        return Array.from(mutation.addedNodes).some((node) => {
            return node instanceof Element && (node.matches('select') || node.querySelector('select'));
        });
    });

    if (shouldInitialize) {
        scheduleSearchableSelectInitialization();
    }
});

if (document.body) {
    searchableSelectObserver.observe(document.body, { childList: true, subtree: true });
} else {
    document.addEventListener('DOMContentLoaded', () => {
        searchableSelectObserver.observe(document.body, { childList: true, subtree: true });
    });
}

function formattedDateValue(value) {
    const match = String(value || '').match(/^(\d{4})-(\d{2})-(\d{2})$/);

    return match ? `${match[3]}-${match[2]}-${match[1]}` : '';
}

function dateInputPlaceholder(input = null) {
    const specifiedPlaceholder = input instanceof HTMLInputElement
        ? input.dataset.datePlaceholder?.trim()
        : '';

    if (specifiedPlaceholder) return specifiedPlaceholder;

    return document.documentElement.lang.toLowerCase().startsWith('ar') ? 'التاريخ' : 'Date';
}

function isDateInputLayoutClass(className) {
    const normalizedClassName = className.replace(/^!/, '').replace(/^(?:sm|md|lg|xl|2xl):/, '');

    return /^(?:w-|min-w-|max-w-|m[trblxy]?-|self-|justify-self-|col-span-|row-span-|flex-|basis-|grow|shrink)/.test(normalizedClassName);
}

function syncFormattedDateInputAppearance(input, wrapper, display) {
    const internalClasses = ['formatted-date-input__native', 'date-input--empty', 'date-input--filled'];
    const inputClasses = Array.from(input.classList)
        .filter((className) => !internalClasses.includes(className));
    const layoutClasses = inputClasses.filter(isDateInputLayoutClass);
    const controlClasses = inputClasses.filter((className) => !isDateInputLayoutClass(className));

    const isMobileTableFilterCriterion = wrapper.classList.contains('mobile-table-filter-criterion')
        || input.classList.contains('mobile-table-filter-criterion');

    wrapper.className = ['formatted-date-input', ...layoutClasses].join(' ');
    wrapper.classList.toggle('mobile-table-filter-criterion', isMobileTableFilterCriterion);
    input.classList.remove('mobile-table-filter-criterion');
    display.className = [...controlClasses, 'formatted-date-input__display'].join(' ');

    if (input.hasAttribute('data-flux-control')) {
        display.setAttribute('data-flux-control', '');
    } else {
        display.removeAttribute('data-flux-control');
    }

    if (input.getAttribute('aria-invalid') === 'true') {
        display.setAttribute('aria-invalid', 'true');
    } else {
        display.removeAttribute('aria-invalid');
    }
}

function createDatePickerIcon() {
    const namespace = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(namespace, 'svg');
    const outline = document.createElementNS(namespace, 'rect');
    const topLine = document.createElementNS(namespace, 'path');
    const bindingLine = document.createElementNS(namespace, 'path');

    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '1.8');
    svg.setAttribute('stroke-linecap', 'round');
    svg.setAttribute('stroke-linejoin', 'round');
    svg.setAttribute('aria-hidden', 'true');
    svg.classList.add('formatted-date-input__calendar-icon');
    outline.setAttribute('x', '3');
    outline.setAttribute('y', '5');
    outline.setAttribute('width', '18');
    outline.setAttribute('height', '16');
    outline.setAttribute('rx', '2');
    topLine.setAttribute('d', 'M3 10h18');
    bindingLine.setAttribute('d', 'M8 3v4m8-4v4');
    svg.append(outline, topLine, bindingLine);

    return svg;
}

function createDateClearIcon() {
    const clear = document.createElement('span');

    clear.classList.add('formatted-date-input__clear-icon');
    clear.setAttribute('aria-hidden', 'true');
    clear.textContent = '×';

    return clear;
}

function restoreFormattedDatePicker(picker) {
    if (!(picker instanceof HTMLButtonElement) || !picker.classList.contains('formatted-date-input__picker')) return;

    const hasDateIcons = picker.childElementCount === 2
        && picker.firstElementChild?.classList.contains('formatted-date-input__calendar-icon')
        && picker.lastElementChild?.classList.contains('formatted-date-input__clear-icon');

    if (!hasDateIcons) picker.replaceChildren(createDatePickerIcon(), createDateClearIcon());
    picker.dataset.modalActionIconIgnore = 'true';
    picker.classList.remove(
        'admin-icon-button',
        'admin-modal-action-button',
        'admin-icon-button--accent',
        'admin-icon-button--danger',
        'mobile-table-header-action',
        'mobile-table-header-action--native-icon',
    );
    picker.removeAttribute('data-modal-action-icon');
    picker.removeAttribute('data-mobile-table-header-action');
}

let activeNativeDateInput = null;

function closeActiveNativeDatePicker() {
    if (!(activeNativeDateInput instanceof HTMLInputElement)) return;

    activeNativeDateInput.blur();
    activeNativeDateInput = null;
}

function openNativeDatePicker(input) {
    if (input.disabled || input.readOnly) return;

    closeActiveNativeDatePicker();
    activeNativeDateInput = input;

    try {
        input.focus({ preventScroll: true });
    } catch (_error) {
        input.focus();
    }

    if (typeof input.showPicker === 'function') {
        try {
            input.showPicker();

            return;
        } catch (_error) {
            // Older Safari versions fall back to a trusted native click.
        }
    }

    input.click();
}

function enhanceDateInput(input) {
    if (!(input instanceof HTMLInputElement) || input.type !== 'date' || input.dataset.dateFormatNative === 'true') return;

    const clearable = input.dataset.clearable !== 'false';
    const existingWrapper = input.nextElementSibling?.classList.contains('formatted-date-input')
        ? input.nextElementSibling
        : null;

    if (input.dataset.dateFormatBound === 'true' && existingWrapper) {
        const existingDisplay = existingWrapper.querySelector('.formatted-date-input__display');
        const existingPicker = existingWrapper.querySelector('.formatted-date-input__picker');

        if (existingDisplay instanceof HTMLInputElement) {
            syncFormattedDateInputAppearance(input, existingWrapper, existingDisplay);
        }

        restoreFormattedDatePicker(existingPicker);

        input.formattedDateSync?.();

        return;
    }

    existingWrapper?.remove();
    input.dataset.dateFormatBound = 'true';
    input.classList.remove('date-input--empty', 'date-input--filled');
    input.classList.add('formatted-date-input__native');
    input.tabIndex = -1;
    input.setAttribute('aria-hidden', 'true');

    const wrapper = document.createElement('div');
    wrapper.className = 'formatted-date-input';
    wrapper.setAttribute('wire:ignore', '');

    const display = document.createElement('input');
    display.type = 'text';
    display.inputMode = 'none';
    display.autocomplete = 'off';
    display.readOnly = true;
    display.dir = 'ltr';
    display.placeholder = dateInputPlaceholder(input);
    display.className = 'formatted-date-input__display';
    display.setAttribute('aria-label', input.getAttribute('aria-label') || display.placeholder);

    const picker = document.createElement('button');
    picker.type = 'button';
    picker.tabIndex = -1;
    picker.className = 'formatted-date-input__picker';
    picker.dataset.modalActionIconIgnore = 'true';
    picker.setAttribute('aria-label', document.documentElement.lang.toLowerCase().startsWith('ar') ? 'اختيار التاريخ' : 'Choose date');
    picker.append(createDatePickerIcon(), createDateClearIcon());

    wrapper.append(display, picker);
    input.insertAdjacentElement('afterend', wrapper);
    syncFormattedDateInputAppearance(input, wrapper, display);
    transferMobileTableFilterCriterion(input, wrapper);

    const stopDateActionEvent = (event) => {
        event.preventDefault();
        event.stopPropagation();
    };
    const openPicker = (event) => {
        stopDateActionEvent(event);
        openNativeDatePicker(input);
    };
    const runPickerAction = (event) => {
        stopDateActionEvent(event);

        if (input.value === '' || !clearable) {
            openNativeDatePicker(input);

            return;
        }

        input.value = '';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
        closeActiveNativeDatePicker();
    };
    const sync = () => {
        syncFormattedDateInputAppearance(input, wrapper, display);
        const isEmpty = input.value === '';
        display.value = formattedDateValue(input.value);
        display.placeholder = dateInputPlaceholder(input);
        display.disabled = input.disabled;
        display.readOnly = true;
        display.classList.toggle('date-input--empty', isEmpty);
        display.classList.toggle('date-input--filled', !isEmpty);
        picker.disabled = input.disabled || input.readOnly;
        picker.setAttribute('aria-label', isEmpty || !clearable
            ? (document.documentElement.lang.toLowerCase().startsWith('ar') ? 'اختيار التاريخ' : 'Choose date')
            : (document.documentElement.lang.toLowerCase().startsWith('ar') ? 'مسح التاريخ' : 'Clear date'));
        picker.title = picker.getAttribute('aria-label');
        wrapper.classList.toggle('formatted-date-input--has-value', clearable && !isEmpty);
        wrapper.hidden = input.hidden;
    };

    input.formattedDateSync = sync;
    display.addEventListener('click', openPicker);
    display.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' || event.key === ' ' || event.key === 'ArrowDown') openPicker(event);
    });
    picker.addEventListener('click', runPickerAction);
    input.addEventListener('input', sync);
    input.addEventListener('change', () => {
        sync();

        if (activeNativeDateInput === input) closeActiveNativeDatePicker();
    });
    sync();
}

document.addEventListener('pointerdown', (event) => {
    if (!(activeNativeDateInput instanceof HTMLInputElement)) return;

    const wrapper = activeNativeDateInput.nextElementSibling;

    if (wrapper instanceof Element && event.target instanceof Node && wrapper.contains(event.target)) return;

    closeActiveNativeDatePicker();
}, true);

function cleanupOrphanedFormattedDateInputs() {
    document.querySelectorAll('.formatted-date-input').forEach((wrapper) => {
        const input = wrapper.previousElementSibling;

        if (!(input instanceof HTMLInputElement) || input.type !== 'date') wrapper.remove();
    });
}

function initializeFormattedDateInputs(root = document) {
    cleanupDuplicateMobileTableFilterControls();
    cleanupOrphanedFormattedDateInputs();

    if (root instanceof HTMLInputElement && root.type === 'date') enhanceDateInput(root);
    root.querySelectorAll?.('input[type="date"]').forEach(enhanceDateInput);
}

let formattedDateInitializationTimer = null;
let formattedDatePostCommitTimer = null;
function scheduleFormattedDateInitialization() {
    if (formattedDateInitializationTimer) window.clearTimeout(formattedDateInitializationTimer);
    window.requestAnimationFrame(() => initializeFormattedDateInputs());
    formattedDateInitializationTimer = window.setTimeout(() => {
        formattedDateInitializationTimer = null;
        initializeFormattedDateInputs();
    }, 160);
}

function syncFormattedDateInputsAfterCommit() {
    scheduleFormattedDateInitialization();

    if (formattedDatePostCommitTimer) window.clearTimeout(formattedDatePostCommitTimer);
    formattedDatePostCommitTimer = window.setTimeout(() => {
        formattedDatePostCommitTimer = null;
        initializeFormattedDateInputs();
    }, 500);
}

document.addEventListener('DOMContentLoaded', () => initializeFormattedDateInputs());
document.addEventListener('livewire:navigated', () => initializeFormattedDateInputs());
document.addEventListener('livewire:initialized', () => {
    scheduleFormattedDateInitialization();
    window.Livewire?.hook('commit', ({ succeed }) => {
        succeed(() => window.setTimeout(syncFormattedDateInputsAfterCommit));
    });
    window.Livewire?.hook('morph.updated', ({ el }) => {
        if ((el instanceof HTMLInputElement && el.type === 'date') || el.querySelector?.('input[type="date"]')) {
            scheduleFormattedDateInitialization();
        }
    });
    window.Livewire?.hook('morph.added', ({ el }) => initializeFormattedDateInputs(el));
});

const formattedDateObserver = new MutationObserver((mutations) => {
    const datesChanged = mutations.some((mutation) => {
        return [...mutation.addedNodes, ...mutation.removedNodes].some((node) => {
            return node instanceof Element && (node.matches('input[type="date"], .formatted-date-input') || node.querySelector('input[type="date"]'));
        });
    });

    if (datesChanged) scheduleFormattedDateInitialization();
});

if (document.body) {
    formattedDateObserver.observe(document.body, { childList: true, subtree: true });
} else {
    document.addEventListener('DOMContentLoaded', () => formattedDateObserver.observe(document.body, { childList: true, subtree: true }));
}

function createMobileFilterIcon() {
    const namespace = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(namespace, 'svg');
    const circle = document.createElementNS(namespace, 'circle');
    const path = document.createElementNS(namespace, 'path');

    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '2');
    svg.setAttribute('aria-hidden', 'true');
    svg.classList.add('mobile-table-action__icon');
    circle.setAttribute('cx', '11');
    circle.setAttribute('cy', '11');
    circle.setAttribute('r', '7');
    path.setAttribute('d', 'm20 20-3.5-3.5');
    svg.append(circle, path);

    return svg;
}

function createMobileTableActionIcon(kind) {
    const namespace = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(namespace, 'svg');
    const addPath = (definition) => {
        const path = document.createElementNS(namespace, 'path');
        path.setAttribute('d', definition);
        svg.append(path);
        return path;
    };
    const addCircle = (cx, cy, radius) => {
        const circle = document.createElementNS(namespace, 'circle');
        circle.setAttribute('cx', cx);
        circle.setAttribute('cy', cy);
        circle.setAttribute('r', radius);
        svg.append(circle);
        return circle;
    };
    const addRect = (x, y, width, height, radius) => {
        const rect = document.createElementNS(namespace, 'rect');
        rect.setAttribute('x', x);
        rect.setAttribute('y', y);
        rect.setAttribute('width', width);
        rect.setAttribute('height', height);
        rect.setAttribute('rx', radius);
        svg.append(rect);
    };

    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '1.8');
    svg.setAttribute('stroke-linecap', 'round');
    svg.setAttribute('stroke-linejoin', 'round');
    svg.setAttribute('aria-hidden', 'true');
    svg.classList.add('mobile-table-action__icon');

    switch (kind) {
        case 'add':
            addPath('M12 5v14M5 12h14');
            break;
        case 'export':
            addPath('M12 3v12m-4-4 4 4 4-4M5 17v3h14v-3');
            break;
        case 'print':
            addPath('M7 8V4h10v4M7 17H5a2 2 0 0 1-2-2v-4a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v4a2 2 0 0 1-2 2h-2M7 14h10v7H7z');
            addCircle('18', '12', '.5');
            break;
        case 'pdf':
            addPath('M7 3h7l4 4v14H7zM14 3v5h4M9.5 16h5M9.5 12h5');
            break;
        case 'clear':
            addPath('M4 4.5h16v3.6l-6.25 6.1v3.25L10.5 20v-5.5L4 8.1V4.5');
            addCircle('8.65', '14.2', '4').classList.add('clear-filter-icon__badge');
            addPath('m6.95 12.5 3.4 3.4m0-3.4-3.4 3.4').classList.add('clear-filter-icon__mark');
            break;
        case 'settings':
            addCircle('12', '12', '2.5');
            addPath('M19 12a7.6 7.6 0 0 0-.08-1l2-1.5-2-3.45-2.35.95a8 8 0 0 0-1.72-1L14.5 3h-5l-.35 3A8 8 0 0 0 7.43 7L5.08 6.05l-2 3.45L5.08 11a7.6 7.6 0 0 0 0 2l-2 1.5 2 3.45L7.43 17a8 8 0 0 0 1.72 1l.35 3h5l.35-3a8 8 0 0 0 1.72-1l2.35.95 2-3.45-2-1.5c.05-.33.08-.66.08-1Z');
            break;
        case 'view':
            addPath('M4 7h16M4 12h16M4 17h16');
            break;
        case 'search':
            addCircle('11', '11', '7');
            addPath('m20 20-4-4');
            break;
        case 'edit':
            addPath('m4 20 4.2-1 10.7-10.7a2.1 2.1 0 0 0-3-3L5.2 16 4 20Z');
            break;
        case 'delete':
            addPath('M4 7h16M9 7V4h6v3m-8 0 1 13h8l1-13M10 11v5m4-5v5');
            break;
        case 'save':
            svg.setAttribute('viewBox', '300 280 720 720');
            svg.setAttribute('fill', 'currentColor');
            svg.setAttribute('stroke', 'currentColor');
            svg.setAttribute('stroke-width', '16');
            svg.setAttribute('stroke-linecap', 'round');
            svg.setAttribute('stroke-linejoin', 'round');
            svg.dataset.iconName = 'save';
            addPath('M385.8,337.3l453.7-.2c12.7,1.9,18.5,10.5,26.6,18.4,15.3,15.1,30.1,30.7,45,46,13.3,13.7,44.7,39.6,49,57,2.5,150.4.3,301.4,1.1,452-5.8,38-41.8,29.7-69.5,29.7-158.4.2-317.4.6-476,.8-7.7,0-16.3,0-23.8-.2-16.9-.4-29.4-16.2-29.6-32.4V371.5c1-17,5.8-29.8,23.8-34.2h-.3ZM484,354h-94.5c-2.4,0-8.7,5-9,8v552.1c.7,3.5,6.7,9,10,9h37.5v-237.5c0-8,15.7-21.3,24.5-19.5h401.1c7.9-.2,21.5,12.2,21.5,19.5v237.5h56.5c5.9,0,13-10.6,12.5-16.5l-.2-438.9c-.9-5.3-3.2-10.3-6.4-14.6l-90-92c-2.6-2.3-9.8-7-13-7h-18.5v182.5c0,.6-3.2,8-3.8,9.2-4.4,8.1-11.6,12.9-20.7,14.3h-280c-12.4.7-27.5-13.3-27.5-25.5v-180.5h0ZM799,354h-298c.7,1.5,1,2.7,1.1,4.4,1.3,52.8-.4,106.3-1,159,2.7,13.5-4.1,24.1,14.4,25.6,91.4-.5,183,.9,274.4-.7,3.8-.3,9.2-6.5,9.2-9.8v-178.5h-.1ZM858,682.9h-413v240h413v-240Z');
            addPath('M506.7,752.2l287.8-.2c11.2,1.3,11.9,16.5-1,18h-285c-11.4-1.4-12.7-14.6-1.8-17.8h0Z');
            addPath('M800.7,829.3c5.3,4.9,1.7,15.5-6.1,14.7h-288.1c-8.9-2.3-9.9-12.6-1.5-16.6l288.6-.5c2.2,0,5.5.9,7.1,2.4h0Z');
            addPath('M705.7,385.2c16.3,1,36-2.1,51.8-.2,5.2.6,6.1,2.6,6.5,7.5,3.3,35.9-2.6,76.7,0,113.1,0,6.5-3.8,8-9.5,8.5-10.4,1-33.8,1.1-44,0-4.2-.5-7.3-1.9-9-6l-.5-113.6c0-3.6,1.2-7.6,4.8-9.2h0ZM719,402v94h28v-94h-28Z');
            break;
        case 'close':
            addPath('M6 6l12 12M18 6 6 18');
            break;
        case 'approve':
            addCircle('12', '12', '8.5');
            addPath('m8.25 12 2.5 2.5 5-5');
            break;
        case 'decline':
            addCircle('12', '12', '8.5');
            addPath('m9 9 6 6m0-6-6 6');
            break;
        case 'copy':
            addRect('8', '8', '11', '12', '2');
            addPath('M16 8V6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h2');
            break;
        case 'upload':
            addPath('M12 15.5V4m0 0L7.75 8.25M12 4l4.25 4.25M5 13v4.5A2.5 2.5 0 0 0 7.5 20h9a2.5 2.5 0 0 0 2.5-2.5V13');
            break;
        case 'open':
            addRect('4', '4', '16', '16', '3');
            addPath('m9 15 6-6m-5 0h5v5');
            break;
        case 'up':
            addPath('m6 14 6-6 6 6');
            break;
        case 'down':
            addPath('m6 10 6 6 6-6');
            break;
        case 'refresh':
            addPath('M20 6v5h-5M4 18v-5h5M6.1 9A7 7 0 0 1 18.5 7.5L20 11M4 13l1.5 3.5A7 7 0 0 0 17.9 15');
            break;
        case 'transfer':
            addPath('M4 8h14m0 0-3.5-3.5M18 8l-3.5 3.5M20 16H6m0 0 3.5-3.5M6 16l3.5 3.5');
            break;
        default:
            addCircle('6', '12', '1');
            addCircle('12', '12', '1');
            addCircle('18', '12', '1');
    }

    return svg;
}

function modalActionDescriptor(action) {
    const submitsClosestForm = action.matches('button[type="submit"], button:not([type])')
        && !action.hasAttribute('wire:click');
    const formAction = submitsClosestForm
        ? action.closest('form')?.getAttribute('wire:submit')
        : null;
    const attributes = Array.from(action.attributes)
        .filter((attribute) => attribute.name.startsWith('wire:') || attribute.name.startsWith('data-'))
        .map((attribute) => attribute.value);

    return [
        action.textContent,
        action.getAttribute('title'),
        action.getAttribute('aria-label'),
        action.getAttribute('href'),
        formAction,
        ...attributes,
    ].filter(Boolean).join(' ').replace(/\s+/g, ' ').trim().toLocaleLowerCase();
}

function modalActionKind(action) {
    const descriptor = modalActionDescriptor(action);

    if (/\bpdf\b/.test(descriptor)) return 'pdf';
    if (/print|طباعة/.test(descriptor)) return 'print';
    if (/download|export|تنزيل|تحميل|تصدير/.test(descriptor)) return 'export';
    if (/upload|import|رفع|استيراد/.test(descriptor)) return 'upload';
    if (/move.?up|تحريك.*أعلى|تحريك.*اعلى/.test(descriptor)) return 'up';
    if (/move.?down|تحريك.*أسفل|تحريك.*اسفل/.test(descriptor)) return 'down';
    if (/delete|remove|destroy|void|حذف|إزالة|ازالة/.test(descriptor)) return 'delete';
    if (/decline|reject|deactivate|رفض|تعطيل/.test(descriptor)) return 'decline';
    if (/save.?and.?close|حفظ.*(?:إغلاق|اغلاق)/.test(descriptor)) return 'save';
    if (/close|cancel|dismiss|إغلاق|اغلاق|إلغاء|الغاء/.test(descriptor)) return 'close';
    if (/copy|clone|duplicate|نسخ|تكرار/.test(descriptor)) return 'copy';
    if (/edit|تعديل/.test(descriptor)) return 'edit';
    if (/search|find|بحث/.test(descriptor)) return 'search';
    if (/clear|reset|مسح|إعادة ضبط|اعادة ضبط/.test(descriptor)) return 'clear';
    if (/setting|إعداد|اعداد/.test(descriptor)) return 'settings';
    if (/reactivate|refresh|regenerate|generate.?password|إعادة تفعيل|اعادة تفعيل|تحديث كلمة/.test(descriptor)) return 'refresh';
    if (/transfer|move.?money|تحويل/.test(descriptor)) return 'transfer';
    if (/create|add|new|إنشاء|انشاء|إضافة|اضافة|جديد/.test(descriptor)) return 'add';
    if (/view|show|details|preview|open|عرض|تفاصيل|معاينة|فتح/.test(descriptor)) return 'open';
    if (/scan|مسح.*ضوئي/.test(descriptor)) return 'search';
    if (/accept|approve|finali[sz]e|settle|promote|respond|send.?verification|mark|اعتماد|قبول|ترفيع|استجابة|تحقق|تسجيل|إنهاء|انهاء/.test(descriptor)) return 'approve';
    if (/save|update|submit|confirm|apply|post|finish|حفظ|تحديث|تأكيد|تاكيد|تطبيق|إنهاء|انهاء/.test(descriptor)) return 'save';
    if (action.classList.contains('pill-link--danger')) return 'delete';
    if (action.matches('button[type="submit"], button:not([type])') && action.closest('form[wire\\:submit]')) return 'save';

    return null;
}

function initializeAdminModalActionIcons(root = document) {
    const selector = '.admin-modal__body :is(button, a)';
    const actions = [];

    if (root instanceof Element && root.matches(selector)) actions.push(root);
    root.querySelectorAll?.(selector).forEach((action) => actions.push(action));

    actions.forEach((action) => {
        if (action.closest('.formatted-date-input')) {
            // Date fields use their own calendar / compact × state. The popup
            // action enhancer must never turn "Clear date" into Clear filters.
            restoreFormattedDatePicker(action);

            return;
        }
        if (action.closest('.searchable-select')) {
            // Dropdown clear controls must remain the compact native ×. An
            // earlier modal pass may already have replaced one, so restore it
            // while excluding every searchable-select control from icon work.
            restoreSearchableSelectClear(action);

            return;
        }
        if (action.hasAttribute('data-modal-action-icon-ignore')) return;
        if (action.closest('[role="tablist"], [role="listbox"]')) return;
        if (action.classList.contains('admin-icon-button') && action.querySelector(':scope > svg')) return;

        const kind = action.dataset.modalActionForceKind || modalActionKind(action);

        if (!kind) return;

        const label = action.getAttribute('aria-label')
            || action.getAttribute('title')
            || action.textContent.replace(/\s+/g, ' ').trim();
        const isAccent = action.classList.contains('pill-link--accent');
        const isDanger = action.classList.contains('pill-link--danger')
            || action.classList.contains('admin-icon-button--danger')
            || /border-red|text-red/.test(action.className);
        const icon = createMobileTableActionIcon(kind);

        icon.classList.remove('mobile-table-action__icon');
        icon.classList.add('admin-modal-action__icon');
        action.replaceChildren(icon);
        action.classList.remove('pill-link', 'pill-link--compact', 'pill-link--accent', 'pill-link--danger');
        action.classList.add('admin-icon-button', 'admin-modal-action-button');
        if (isAccent) action.classList.add('admin-icon-button--accent');
        if (isDanger) action.classList.add('admin-icon-button--danger');
        action.dataset.modalActionIcon = kind;
        action.setAttribute('aria-label', label);
        action.setAttribute('title', action.getAttribute('title') || label);
    });
}

let adminModalActionObserverStarted = false;

function startAdminModalActionObserver() {
    initializeAdminModalActionIcons(document);

    if (adminModalActionObserverStarted || !document.body) return;

    const observer = new MutationObserver((mutations) => {
        const modalRoots = new Set();

        mutations.forEach((mutation) => {
            const target = mutation.target instanceof Element
                ? mutation.target.closest('.admin-modal')
                : null;

            if (target) modalRoots.add(target);

            mutation.addedNodes.forEach((node) => {
                if (!(node instanceof Element)) return;
                if (node.matches('.admin-modal')) modalRoots.add(node);
                node.querySelectorAll?.('.admin-modal').forEach((modal) => modalRoots.add(modal));
            });
        });

        modalRoots.forEach((modal) => initializeAdminModalActionIcons(modal));
    });

    observer.observe(document.body, { childList: true, subtree: true });
    adminModalActionObserverStarted = true;
}

document.addEventListener('DOMContentLoaded', startAdminModalActionObserver);
document.addEventListener('livewire:navigated', startAdminModalActionObserver);

function mobileTableActionKind(action) {
    const descriptor = [
        action.textContent,
        action.getAttribute('title'),
        action.getAttribute('aria-label'),
        action.getAttribute('href'),
        action.getAttribute('wire:click'),
    ].filter(Boolean).join(' ').toLocaleLowerCase();

    if (/pdf/.test(descriptor)) return 'pdf';
    if (/print|طباعة/.test(descriptor)) return 'print';
    if (/export|download|تصدير|تنزيل/.test(descriptor)) return 'export';
    if (/create|add|new|opencreate|إنشاء|انشاء|إضافة|اضافة|جديد/.test(descriptor)) return 'add';
    if (/clear|reset|مسح|إلغاء التصفية|الغاء التصفية/.test(descriptor)) return 'clear';
    if (/setting|إعداد|اعداد/.test(descriptor)) return 'settings';
    if (/view|show|عرض/.test(descriptor)) return 'view';
    if (/search|filter|بحث|تصفية|فلتر/.test(descriptor)) return 'search';

    return 'more';
}

function initializeMobileTableHeaderActions(toolbar) {
    const actions = Array.from(toolbar.querySelectorAll('a, button')).filter((action) => (
        action.closest('.mobile-table-filter-criterion') === null
        && !action.hasAttribute('data-mobile-table-filter-open')
        && !action.hasAttribute('data-mobile-table-filter-submit')
        && action.closest('.admin-toolbar__controls, [data-mobile-table-filter-controls], .admin-toolbar') === toolbar
    ));

    actions.forEach((action) => {
        const label = action.getAttribute('aria-label')
            || action.getAttribute('title')
            || action.textContent.trim();

        action.dataset.mobileTableHeaderAction = 'true';
        action.classList.add('mobile-table-header-action');
        action.setAttribute('aria-label', label);
        action.setAttribute('title', action.getAttribute('title') || label);

        const nativeIcons = Array.from(action.querySelectorAll(':scope > svg:not(.mobile-table-action__icon)'));

        if (action.classList.contains('admin-icon-button') && nativeIcons.length > 0) {
            // Shared symbol buttons already ship with their final icon. Remove
            // responsive icons left by an earlier enhancement or Livewire
            // morph, and collapse any restored native duplicates to one.
            action.querySelectorAll(':scope > .mobile-table-action__icon').forEach((icon) => icon.remove());
            nativeIcons.slice(1).forEach((icon) => icon.remove());
            action.classList.add('mobile-table-header-action--native-icon');

            return;
        }

        action.classList.remove('mobile-table-header-action--native-icon');

        // Livewire may restore the server-rendered button contents while leaving
        // the enhancement marker in place. Re-create the mobile icon whenever
        // that happens instead of returning the action to its desktop label.
        if (!action.querySelector('.mobile-table-action__icon')) {
            action.prepend(createMobileTableActionIcon(mobileTableActionKind(action)));
        }
    });
}

let mobileTableFilterScrollY = null;

function isMobileTableFilterPopoverOpen(toolbar) {
    if (!(toolbar instanceof HTMLElement) || !toolbar.hasAttribute('popover')) return false;

    try {
        return toolbar.matches(':popover-open');
    } catch {
        return toolbar.dataset.mobileTableFilterTopLayer === 'true';
    }
}

function ensureMobileTableFilterBackdrop() {
    let backdrop = document.querySelector('[data-mobile-table-filter-backdrop]');

    if (!backdrop) {
        backdrop = document.createElement('div');
        backdrop.className = 'mobile-table-filter-backdrop';
        backdrop.dataset.mobileTableFilterBackdrop = '';
        backdrop.setAttribute('aria-hidden', 'true');
        document.body.append(backdrop);
    }

    return backdrop;
}

function lockMobileTableFilterViewport() {
    if (mobileTableFilterScrollY === null) {
        mobileTableFilterScrollY = window.scrollY;
        document.body.style.setProperty('--mobile-table-filter-scroll-y', `${mobileTableFilterScrollY}px`);
    }

    document.documentElement.classList.add('mobile-table-filters-active');
    document.body.classList.add('mobile-table-filters-active');
    ensureMobileTableFilterBackdrop();
}

function unlockMobileTableFilterViewport() {
    const scrollY = mobileTableFilterScrollY;

    document.documentElement.classList.remove('mobile-table-filters-active');
    document.body.classList.remove('mobile-table-filters-active');
    document.body.style.removeProperty('--mobile-table-filter-scroll-y');
    document.querySelector('[data-mobile-table-filter-backdrop]')?.remove();
    mobileTableFilterScrollY = null;

    if (scrollY !== null) {
        window.requestAnimationFrame(() => window.scrollTo(window.scrollX, scrollY));
    }
}

function presentMobileTableFiltersInTopLayer(toolbar) {
    if (!(toolbar instanceof HTMLElement)) return;

    toolbar.setAttribute('role', 'dialog');
    toolbar.setAttribute('aria-modal', 'true');
    toolbar.setAttribute(
        'aria-label',
        toolbar.querySelector('[data-mobile-table-filter-open]')?.getAttribute('aria-label') || 'Search',
    );

    // Safari makes fixed descendants of backdrop-filter elements relative to
    // that element. The browser top layer keeps this popup tied to the viewport
    // without moving it out of its Livewire component.
    if (typeof toolbar.showPopover !== 'function') {
        toolbar.dataset.mobileTableFilterTopLayer = 'fallback';

        return;
    }

    toolbar.setAttribute('popover', 'manual');

    try {
        if (!isMobileTableFilterPopoverOpen(toolbar)) {
            toolbar.showPopover();
        }
        toolbar.dataset.mobileTableFilterTopLayer = 'true';
    } catch {
        toolbar.removeAttribute('popover');
        toolbar.dataset.mobileTableFilterTopLayer = 'fallback';
    }
}

function dismissMobileTableFilterTopLayer(toolbar) {
    if (!(toolbar instanceof HTMLElement)) return;

    if (typeof toolbar.hidePopover === 'function' && isMobileTableFilterPopoverOpen(toolbar)) {
        try {
            toolbar.hidePopover();
        } catch {
            // Removing the attribute below also restores the toolbar in place.
        }
    }

    toolbar.removeAttribute('popover');
    toolbar.removeAttribute('role');
    toolbar.removeAttribute('aria-modal');
    toolbar.removeAttribute('aria-label');
    delete toolbar.dataset.mobileTableFilterTopLayer;
}

function initializeMobileTableFilters(root = document) {
    cleanupDuplicateMobileTableFilterControls();

    const toolbars = [];
    const selector = '.admin-grid-meta--controls .admin-toolbar__controls, [data-mobile-table-filter-controls], .surface-table > .admin-toolbar, .surface-panel > .admin-toolbar';
    const belongsToTableSurface = (toolbar) => (
        !toolbar.matches('.admin-toolbar')
        || toolbar.parentElement?.matches('.surface-table')
        || Boolean(toolbar.parentElement?.querySelector('table'))
    );

    if (root instanceof Element && root.matches(selector) && belongsToTableSurface(root)) {
        toolbars.push(root);
    }
    root.querySelectorAll?.(selector).forEach((toolbar) => {
        if (belongsToTableSurface(toolbar)) toolbars.push(toolbar);
    });

    [...new Set(toolbars)].forEach((toolbar) => {
        const criteria = Array.from(toolbar.children).filter((child) => {
            if (child.matches('[data-mobile-table-filter-open], [data-mobile-table-filter-submit], .admin-toolbar__actions')) {
                return false;
            }

            if (child.matches('select.searchable-select__native')) {
                return !child.nextElementSibling?.classList.contains('searchable-select');
            }

            if (child.matches('input.formatted-date-input__native')) {
                return !child.nextElementSibling?.classList.contains('formatted-date-input');
            }

            return child.matches('[data-mobile-table-filter-group], .admin-filter-field, .searchable-select, .formatted-date-input, input:not([type="hidden"]), select')
                || Boolean(child.querySelector(':scope > input:not([type="hidden"]), :scope > select'));
        });

        Array.from(toolbar.children).forEach((child) => {
            child.classList.toggle('mobile-table-filter-criterion', criteria.includes(child));
        });

        toolbar.classList.add('mobile-table-header-controls');
        initializeMobileTableHeaderActions(toolbar);

        if (criteria.length === 0) return;

        const ownerId = toolbar.closest('[wire\\:id]')?.getAttribute('wire:id') || 'page';
        const criterionNames = criteria.map((criterion, index) => {
            const generatedControl = criterion.matches('.searchable-select, .formatted-date-input')
                ? criterion.previousElementSibling
                : null;
            const control = generatedControl instanceof HTMLInputElement || generatedControl instanceof HTMLSelectElement
                ? generatedControl
                : (criterion.matches('input, select') ? criterion : criterion.querySelector('input, select'));
            const model = Array.from(control?.attributes || [])
                .find((attribute) => attribute.name.startsWith('wire:model'))?.value;

            return control?.id || model || `${control?.tagName || 'filter'}-${index}`;
        });
        const filterKey = `${ownerId}:${criterionNames.join('|')}`;
        const shouldRemainOpen = toolbar.classList.contains('mobile-table-filters--open')
            || (
                document.body.classList.contains('mobile-table-filters-active')
                && document.body.dataset.mobileTableFilterOwner === filterKey
            );

        toolbar.dataset.mobileTableFilters = 'true';
        toolbar.dataset.mobileTableFilterKey = filterKey;
        toolbar.classList.add('mobile-table-filters');

        const isArabic = document.documentElement.dir === 'rtl' || document.documentElement.lang?.startsWith('ar');
        let trigger = Array.from(toolbar.children).find((child) => child.hasAttribute('data-mobile-table-filter-open'));
        if (!trigger) {
            trigger = document.createElement('button');
            trigger.type = 'button';
            trigger.className = 'mobile-table-filter-trigger mobile-table-header-action';
            trigger.dataset.mobileTableFilterOpen = '';
            trigger.setAttribute('aria-label', isArabic ? 'بحث' : 'Search');
            const triggerLabel = document.createElement('span');
            triggerLabel.className = 'mobile-table-filter-trigger__label';
            triggerLabel.textContent = isArabic ? 'بحث' : 'Search';
            trigger.append(createMobileFilterIcon(), triggerLabel);
            toolbar.prepend(trigger);
        }

        let submit = Array.from(toolbar.children).find((child) => child.hasAttribute('data-mobile-table-filter-submit'));
        if (!submit) {
            submit = document.createElement('button');
            submit.type = 'button';
            submit.className = 'mobile-table-filter-submit';
            submit.dataset.mobileTableFilterSubmit = '';
            submit.setAttribute('aria-label', isArabic ? 'بحث' : 'Search');
            submit.setAttribute('title', isArabic ? 'بحث' : 'Search');
            submit.append(createMobileFilterIcon());
            toolbar.append(submit);
        }

        toolbar.classList.toggle('mobile-table-filters--open', shouldRemainOpen);
        const filterSurface = toolbar.closest('.surface-table, .surface-panel');

        if (shouldRemainOpen) {
            filterSurface?.classList.add('mobile-table-filter-surface--open');
            lockMobileTableFilterViewport();
            presentMobileTableFiltersInTopLayer(toolbar);
        } else if (!filterSurface?.querySelector('.mobile-table-filters--open')) {
            filterSurface?.classList.remove('mobile-table-filter-surface--open');
            dismissMobileTableFilterTopLayer(toolbar);
        }

        trigger.setAttribute('aria-expanded', shouldRemainOpen ? 'true' : 'false');
        updateExternalMobileFilterTriggers(toolbar, shouldRemainOpen);
    });
}

function updateExternalMobileFilterTriggers(toolbar, expanded) {
    if (!toolbar.id) return;

    document.querySelectorAll('[data-mobile-table-filter-target]').forEach((trigger) => {
        if (trigger.dataset.mobileTableFilterTarget === toolbar.id) {
            trigger.setAttribute('aria-expanded', String(expanded));
        }
    });
}

function openMobileTableFilters(toolbar) {
    if (!(toolbar instanceof Element)) return;

    const openToolbar = document.querySelector('.mobile-table-filters--open');
    if (openToolbar && openToolbar !== toolbar) {
        closeMobileTableFilters(openToolbar);
    }

    toolbar.classList.add('mobile-table-filters--open');
    toolbar.closest('.surface-table, .surface-panel')
        ?.classList.add('mobile-table-filter-surface--open');
    toolbar.querySelector('[data-mobile-table-filter-open]')?.setAttribute('aria-expanded', 'true');
    updateExternalMobileFilterTriggers(toolbar, true);
    document.body.dataset.mobileTableFilterOwner = toolbar.dataset.mobileTableFilterKey || '';
    lockMobileTableFilterViewport();
    presentMobileTableFiltersInTopLayer(toolbar);
}

function closeMobileTableFilters(toolbar) {
    if (toolbar instanceof Element) {
        dismissMobileTableFilterTopLayer(toolbar);
        toolbar.classList.remove('mobile-table-filters--open');
        toolbar.closest('.surface-table, .surface-panel')
            ?.classList.remove('mobile-table-filter-surface--open');
        toolbar.querySelector('[data-mobile-table-filter-open]')?.setAttribute('aria-expanded', 'false');
        updateExternalMobileFilterTriggers(toolbar, false);
        initializeMobileTableHeaderActions(toolbar);
    }

    document.querySelectorAll('.mobile-table-filter-surface--open').forEach((surface) => {
        surface.classList.remove('mobile-table-filter-surface--open');
    });

    delete document.body.dataset.mobileTableFilterOwner;

    if (!document.querySelector('.mobile-table-filters--open')) {
        unlockMobileTableFilterViewport();
    }

    // Closing a filter popup commonly coincides with a Livewire morph. Run once
    // after the current frame so its restored controls keep the mobile icons.
    window.requestAnimationFrame(() => initializeMobileTableFilters());
}

function submitMobileTableFilters(toolbar) {
    if (!(toolbar instanceof Element)) return;

    const componentId = toolbar.closest('[wire\\:id]')?.getAttribute('wire:id');
    const component = componentId ? window.Livewire?.find(componentId) : null;

    component?.$refresh?.();
    closeMobileTableFilters(toolbar);
}

document.addEventListener('click', (event) => {
    const openButton = event.target.closest?.('[data-mobile-table-filter-open]');
    if (openButton) {
        const toolbar = openButton.dataset.mobileTableFilterTarget
            ? document.getElementById(openButton.dataset.mobileTableFilterTarget)
            : openButton.closest('.mobile-table-filters');
        openMobileTableFilters(toolbar);

        return;
    }

    const submitButton = event.target.closest?.('[data-mobile-table-filter-submit]');
    if (submitButton) {
        submitMobileTableFilters(submitButton.closest('.mobile-table-filters'));

        return;
    }

    const openToolbar = document.querySelector('.mobile-table-filters--open');
    if (openToolbar && !event.target.closest?.('.mobile-table-filters--open')) {
        closeMobileTableFilters(openToolbar);
    }
});

document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
        closeMobileTableFilters(document.querySelector('.mobile-table-filters--open'));
    }
});

document.addEventListener('DOMContentLoaded', () => initializeMobileTableFilters());
document.addEventListener('livewire:navigating', () => closeMobileTableFilters(document.querySelector('.mobile-table-filters--open')));
document.addEventListener('livewire:navigated', () => {
    closeMobileTableFilters(document.querySelector('.mobile-table-filters--open'));
    initializeMobileTableFilters();
});
document.addEventListener('livewire:initialized', () => {
    window.Livewire?.hook('morph.updated', ({ el }) => {
        initializeMobileTableFilters(el);
        window.requestAnimationFrame(() => initializeMobileTableFilters());
    });
    window.Livewire?.hook('morph.added', ({ el }) => {
        initializeMobileTableFilters(el);
        window.requestAnimationFrame(() => initializeMobileTableFilters());
    });
});

function livewireBoundModelName(element) {
    return Array.from(element?.attributes || [])
        .find((attribute) => attribute.name.startsWith('wire:model'))
        ?.value || '';
}

function isLivewireSearchInput(element) {
    if (!(element instanceof HTMLInputElement)) {
        return false;
    }

    const model = livewireBoundModelName(element);

    return /(^|[._-])search($|[._-])/i.test(model);
}

function findLivewireSearchInput(component, state) {
    if (state.id) {
        const input = document.getElementById(state.id);

        if (input instanceof HTMLInputElement && component.el.contains(input)) {
            return input;
        }
    }

    return Array.from(component.el.querySelectorAll('input'))
        .find((input) => livewireBoundModelName(input) === state.model) || null;
}

function restoreLivewireSearchFocus(component, state) {
    const input = findLivewireSearchInput(component, state);

    if (!(input instanceof HTMLInputElement) || document.activeElement === input) {
        return;
    }

    // Do not steal focus when the user deliberately moved to another control
    // while the debounced table request was in flight.
    if (document.activeElement && document.activeElement !== document.body) {
        return;
    }

    input.focus({ preventScroll: true });

    if (state.selectionStart === null || state.selectionEnd === null) {
        return;
    }

    try {
        input.setSelectionRange(state.selectionStart, state.selectionEnd, state.selectionDirection || 'none');
    } catch (_error) {
        // Input types without text selection still keep the restored focus.
    }
}

document.addEventListener('livewire:initialized', () => {
    const searchFocusStates = new WeakMap();

    window.Livewire?.hook('morph', ({ component }) => {
        searchFocusStates.delete(component);
        const input = document.activeElement;

        if (!isLivewireSearchInput(input) || !component.el.contains(input)) {
            return;
        }

        // Capture immediately before the DOM changes. The user can keep typing
        // or move the caret while the search request is in flight.
        searchFocusStates.set(component, {
            id: input.id,
            model: livewireBoundModelName(input),
            selectionStart: input.selectionStart,
            selectionEnd: input.selectionEnd,
            selectionDirection: input.selectionDirection,
        });
    });

    window.Livewire?.hook('morphed', ({ component }) => {
        const state = searchFocusStates.get(component);
        searchFocusStates.delete(component);

        if (!state) return;

        window.requestAnimationFrame(() => restoreLivewireSearchFocus(component, state));
    });
});

const mobileTableFilterObserver = new MutationObserver((mutations) => {
    const selector = '.admin-grid-meta--controls .admin-toolbar__controls, [data-mobile-table-filter-controls]';
    const shouldInitialize = mutations.some((mutation) => {
        if (mutation.target instanceof Element && (
            mutation.target.matches(selector)
            || mutation.target.closest(selector)
        )) {
            return true;
        }

        return Array.from(mutation.addedNodes).some((node) => node instanceof Element && (
            node.matches(selector)
            || node.querySelector(selector)
        ));
    });

    if (shouldInitialize) {
        initializeMobileTableFilters();
    }
});

if (document.body) {
    mobileTableFilterObserver.observe(document.body, { childList: true, subtree: true });
} else {
    document.addEventListener('DOMContentLoaded', () => mobileTableFilterObserver.observe(document.body, { childList: true, subtree: true }));
}

const financeNumberInputSelector = 'input[data-thousand-separator], input[data-original-invoice-no-input]';

function normalizeFinanceNumberInputValue(value) {
    return String(value ?? '').replace(/[\s,\u00a0,\u066c,\u060c]/g, '');
}

function groupFinanceIntegerPart(value) {
    return value.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
}

function formatFinanceNumberInputValue(value) {
    const initialValue = String(value ?? '').trim();

    if (['', '-', '.', '-.'].includes(initialValue)) {
        return initialValue;
    }

    let normalizedValue = normalizeFinanceNumberInputValue(initialValue);
    const isNegative = normalizedValue.startsWith('-');

    normalizedValue = normalizedValue.replace(/^-/, '');

    const hasDecimalPoint = normalizedValue.includes('.');
    const hasTrailingDecimalPoint = normalizedValue.endsWith('.');
    const [rawInteger = '', ...rawDecimalParts] = normalizedValue.split('.');
    const integerPart = rawInteger.replace(/\D/g, '').replace(/^0+(?=\d)/, '');
    const decimalPart = rawDecimalParts.join('').replace(/\D/g, '');

    if (integerPart === '' && decimalPart === '') {
        return isNegative ? '-' : '';
    }

    const formattedInteger = groupFinanceIntegerPart(integerPart === '' ? '0' : integerPart);
    const formattedDecimal = hasDecimalPoint || hasTrailingDecimalPoint ? `.${decimalPart}` : '';

    return `${isNegative ? '-' : ''}${formattedInteger}${formattedDecimal}`;
}

function formatFinanceNumberInput(input) {
    const previousValue = input.value;
    const isInvoiceNumber = input.hasAttribute('data-original-invoice-no-input');
    const formattedValue = isInvoiceNumber
        ? `№ ${previousValue.replace(/^\s*(?:№\s*)*/, '')}`
        : formatFinanceNumberInputValue(previousValue);

    if (previousValue === formattedValue) {
        return;
    }

    const cursorFromEnd = previousValue.length - (input.selectionStart ?? previousValue.length);
    input.value = formattedValue;

    if (document.activeElement === input && input.selectionStart !== null) {
        const nextCursor = Math.max(formattedValue.length - cursorFromEnd, isInvoiceNumber ? 2 : 0);

        try {
            input.setSelectionRange(nextCursor, nextCursor);
        } catch (_error) {
            // Some mobile keyboards do not allow selection changes while composing.
        }
    }
}

function initializeFinanceNumberInputs() {
    document.querySelectorAll(financeNumberInputSelector).forEach((input) => {
        if (input instanceof HTMLInputElement) {
            formatFinanceNumberInput(input);
        }
    });
}

function scheduleFinanceNumberInitialization() {
    window.requestAnimationFrame(initializeFinanceNumberInputs);

    [80, 220, 500].forEach((delay) => {
        window.setTimeout(initializeFinanceNumberInputs, delay);
    });
}

document.addEventListener('input', (event) => {
    const input = event.target instanceof HTMLInputElement
        ? event.target.closest(financeNumberInputSelector)
        : null;

    if (input instanceof HTMLInputElement) {
        formatFinanceNumberInput(input);
    }
}, true);

document.addEventListener('DOMContentLoaded', scheduleFinanceNumberInitialization);
document.addEventListener('livewire:navigated', scheduleFinanceNumberInitialization);
document.addEventListener('livewire:initialized', scheduleFinanceNumberInitialization);
document.addEventListener('livewire:update', scheduleFinanceNumberInitialization);
document.addEventListener('livewire:commit', scheduleFinanceNumberInitialization);

const financeNumberInputObserver = new MutationObserver((mutations) => {
    const shouldInitialize = mutations.some((mutation) => {
        if (mutation.target instanceof HTMLInputElement && mutation.target.matches(financeNumberInputSelector)) {
            return true;
        }

        return Array.from(mutation.addedNodes).some((node) => {
            return node instanceof Element && (node.matches(financeNumberInputSelector) || node.querySelector(financeNumberInputSelector));
        });
    });

    if (shouldInitialize) {
        scheduleFinanceNumberInitialization();
    }
});

if (document.body) {
    financeNumberInputObserver.observe(document.body, { childList: true, subtree: true });
} else {
    document.addEventListener('DOMContentLoaded', () => {
        financeNumberInputObserver.observe(document.body, { childList: true, subtree: true });
    });
}

function initializePublicGallerySliders() {
    document.querySelectorAll('[data-public-gallery-slider]').forEach((slider) => {
        if (slider.dataset.bound === 'true') {
            return;
        }

        const slides = Array.from(slider.querySelectorAll('[data-public-gallery-slide]'));

        if (slides.length === 0) {
            return;
        }

        slider.dataset.bound = 'true';

        const dots = Array.from(slider.querySelectorAll('[data-public-gallery-dot]'));
        const next = slider.querySelector('[data-public-gallery-next]');
        const previous = slider.querySelector('[data-public-gallery-prev]');
        let activeIndex = Math.max(slides.findIndex((slide) => slide.classList.contains('is-active')), 0);
        let timer = null;

        const show = (index) => {
            activeIndex = (index + slides.length) % slides.length;

            slides.forEach((slide, slideIndex) => {
                slide.classList.toggle('is-active', slideIndex === activeIndex);
            });

            dots.forEach((dot, dotIndex) => {
                dot.classList.toggle('is-active', dotIndex === activeIndex);
            });
        };

        const stop = () => {
            if (timer) {
                window.clearInterval(timer);
                timer = null;
            }
        };

        const start = () => {
            stop();

            if (slides.length > 1) {
                timer = window.setInterval(() => show(activeIndex + 1), 5200);
            }
        };

        next?.addEventListener('click', () => {
            show(activeIndex + 1);
            start();
        });

        previous?.addEventListener('click', () => {
            show(activeIndex - 1);
            start();
        });

        dots.forEach((dot, dotIndex) => {
            dot.addEventListener('click', () => {
                show(dotIndex);
                start();
            });
        });

        slider.addEventListener('mouseenter', stop);
        slider.addEventListener('mouseleave', start);
        show(activeIndex);
        start();
    });
}

document.addEventListener('DOMContentLoaded', initializePublicGallerySliders);
document.addEventListener('livewire:navigated', initializePublicGallerySliders);

function adminToastRegion() {
    let region = document.getElementById('admin-toast-region');

    if (region) {
        return region;
    }

    region = document.createElement('div');
    region.id = 'admin-toast-region';
    region.className = 'admin-toast-region';
    region.setAttribute('aria-live', 'polite');
    region.setAttribute('aria-atomic', 'true');
    document.body.appendChild(region);

    return region;
}

let lastAdminToastText = '';
let lastAdminToastAt = 0;
let activeAdminToast = null;
let adminToastDismissTimer = null;
let adminToastRemovalTimer = null;

function adminToastIconName(message, type) {
    const text = String(message || '').toLocaleLowerCase();

    if (type === 'error') return 'error';
    if (type === 'warning') return 'warning';
    if (/(حذف|محذوف|إزالة|أزيل|delete|deleted|remove|removed)/u.test(text)) return 'delete';
    if (/(نسخة احتياطية|نسخ احتياطي|backup)/u.test(text)) return 'backup';
    if (/(رفع|تحميل|استيراد|upload|uploaded|import|imported)/u.test(text)) return 'upload';
    if (/(تحويل|نقل|صرافة|transfer|transferred|exchange)/u.test(text)) return 'transfer';
    if (/(إضافة|أضيف|إنشاء|created|added)/u.test(text)) return 'add';
    if (/(تحديث|تعديل|updated|edited)/u.test(text)) return 'edit';

    return type === 'info' ? 'info' : 'success';
}

function createAdminToastIcon(name) {
    const icon = document.createElement('span');
    icon.className = `admin-toast__icon admin-toast__icon--${name}`;
    icon.setAttribute('aria-hidden', 'true');

    const paths = {
        add: '<rect x="4" y="4" width="16" height="16" rx="4"/><path stroke-linecap="round" d="M12 8v8m-4-4h8"/>',
        backup: '<ellipse cx="11" cy="5.5" rx="7" ry="3"/><path d="M4 5.5v5c0 1.65 3.13 3 7 3 1.02 0 1.99-.1 2.86-.28M4 10.5v5c0 1.65 3.13 3 7 3h.5"/><path stroke-linecap="round" stroke-linejoin="round" d="m15 17 1.8 1.8L21 14.5"/>',
        delete: '<path stroke-linecap="round" stroke-linejoin="round" d="M5 7h14M9 7V4h6v3m-8 0 .8 13h8.4L17 7M10 11v5m4-5v5"/>',
        edit: '<path stroke-linecap="round" stroke-linejoin="round" d="M13.5 6.5 17.5 10.5M5 19l4.5-1 9-9a2.83 2.83 0 0 0-4-4l-9 9L5 19Z"/><path stroke-linecap="round" d="M13 19h6"/>',
        error: '<circle cx="12" cy="12" r="9"/><path stroke-linecap="round" d="m8.5 8.5 7 7m0-7-7 7"/>',
        info: '<path stroke-linecap="round" d="M12 10v7m0-10h.01"/><circle cx="12" cy="12" r="9"/>',
        success: '<circle cx="12" cy="12" r="9"/><path stroke-linecap="round" stroke-linejoin="round" d="m8 12.3 2.7 2.7 5.6-6"/>',
        transfer: '<path stroke-linecap="round" stroke-linejoin="round" d="M4 8h13m0 0-3-3m3 3-3 3M20 16H7m0 0 3 3m-3-3 3-3"/>',
        upload: '<path stroke-linecap="round" stroke-linejoin="round" d="M7.5 18.5H6a4 4 0 0 1-.3-7.99A6.5 6.5 0 0 1 18.2 9a4.5 4.5 0 0 1-.7 9.45M12 20V10m0 0-3 3m3-3 3 3"/>',
        warning: '<path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 3h.01M10.3 4.8 3.4 17a2 2 0 0 0 1.7 3h13.8a2 2 0 0 0 1.7-3L13.7 4.8a2 2 0 0 0-3.4 0Z"/>',
    };

    icon.innerHTML = `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9">${paths[name] || paths.success}</svg>`;

    return icon;
}

function dismissAdminToast(toast = activeAdminToast, immediate = false) {
    if (!toast) return;

    window.clearTimeout(adminToastDismissTimer);
    window.clearTimeout(adminToastRemovalTimer);
    adminToastDismissTimer = null;
    adminToastRemovalTimer = null;

    if (immediate) {
        toast.remove();
    } else {
        toast.classList.remove('is-visible');
        adminToastRemovalTimer = window.setTimeout(() => toast.remove(), 220);
    }

    if (activeAdminToast === toast) activeAdminToast = null;
}

function showAdminToast(message, type = 'success') {
    const text = String(message || '').trim();
    const now = Date.now();

    if (!text) {
        return;
    }

    if (text === lastAdminToastText && now - lastAdminToastAt < 700) {
        return;
    }

    lastAdminToastText = text;
    lastAdminToastAt = now;

    dismissAdminToast(activeAdminToast, true);

    const toast = document.createElement('div');
    toast.className = `admin-toast admin-toast--${type}`;
    toast.setAttribute('role', type === 'error' ? 'alert' : 'status');

    const messageElement = document.createElement('p');
    messageElement.className = 'admin-toast__message';
    messageElement.textContent = text;

    const close = document.createElement('button');
    close.type = 'button';
    close.className = 'admin-toast__close';
    close.setAttribute('aria-label', document.documentElement.lang === 'ar' ? 'إغلاق الإشعار' : 'Dismiss notification');
    close.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" d="m7 7 10 10M17 7 7 17"/></svg>';
    close.addEventListener('click', () => dismissAdminToast(toast));

    toast.append(createAdminToastIcon(adminToastIconName(text, type)), messageElement, close);

    adminToastRegion().replaceChildren(toast);
    activeAdminToast = toast;

    requestAnimationFrame(() => {
        toast.classList.add('is-visible');
    });

    adminToastDismissTimer = window.setTimeout(() => dismissAdminToast(toast), 5000);
}

function initializeFlashToasts(root = document) {
    const selector = '.flash-success:not([data-inline-flash]), [data-toast-message]';
    const sources = [];

    if (root.matches?.(selector)) sources.push(root);
    sources.push(...(root.querySelectorAll?.(selector) || []));

    sources.forEach((source) => {
        if (source.dataset.adminToastConsumed === 'true') return;

        const message = source.textContent?.trim();
        if (!message) return;

        source.dataset.adminToastConsumed = 'true';
        source.classList.add('flash-notification-source');
        source.setAttribute('aria-hidden', 'true');
        showAdminToast(message, source.dataset.toastType || 'success');
    });
}

document.addEventListener('DOMContentLoaded', () => initializeFlashToasts());
document.addEventListener('livewire:navigated', () => initializeFlashToasts());
document.addEventListener('livewire:initialized', () => {
    window.Livewire?.hook('morph.updated', ({ el }) => initializeFlashToasts(el));
    window.Livewire?.hook('morph.added', ({ el }) => initializeFlashToasts(el));
});

function handleQuickAttendanceScanSucceeded(event) {
    const detail = Array.isArray(event) ? event[0] : event?.detail ?? event;

    showAdminToast(detail?.message, 'success');
}

document.addEventListener('quick-attendance-scan-succeeded', handleQuickAttendanceScanSucceeded);

document.addEventListener('livewire:init', () => {
    window.Livewire?.on?.('quick-attendance-scan-succeeded', handleQuickAttendanceScanSucceeded);
});

function initializeQuickAttendanceScanners() {
    document.querySelectorAll('[data-quick-attendance-scanner]').forEach((root) => {
        if (!(root instanceof HTMLElement) || root.dataset.bound === 'true') {
            return;
        }

        root.dataset.bound = 'true';

        const video = root.querySelector('[data-quick-attendance-video]');
        const startButton = root.querySelector('[data-quick-attendance-start]');
        const stopButton = root.querySelector('[data-quick-attendance-stop]');
        const camera = root.querySelector('[data-quick-attendance-camera]');
        const previewCanvas = root.querySelector('[data-quick-attendance-preview]');
        const cameraDisabled = startButton?.disabled ?? false;
        const usesCanvasPreview = previewCanvas instanceof HTMLCanvasElement
            && shouldUseCanvasCameraPreview(navigator);
        let cameraSession = 0;
        let stream = null;
        let detector = null;
        let scanning = false;
        let lastValue = '';
        let lastSeenAt = 0;
        let lastFrameScanAt = 0;
        let qrCanvas = null;
        let qrContext = null;
        let fallbackReader = null;
        let fallbackReaderPromise = null;
        let lastFallbackScanAt = 0;
        let lastPreviewPaintAt = 0;

        const messageText = (key, fallback = '') => root.dataset[key] || fallback;

        const setMessage = (text, type = 'info') => {
            const currentMessage = root.querySelector('[data-quick-attendance-message]');
            if (currentMessage) {
                currentMessage.textContent = text;
                currentMessage.dataset.feedbackType = type;
            }
        };

        const setCameraState = (state) => {
            if (camera) camera.dataset.cameraState = state;
            if (startButton) startButton.disabled = cameraDisabled || state === 'starting';
        };

        const component = () => {
            const componentRoot = root.closest('[wire\\:id]');
            const componentId = componentRoot?.getAttribute('wire:id');

            return componentId && window.Livewire ? window.Livewire.find(componentId) : null;
        };

        const stop = () => {
            cameraSession += 1;
            scanning = false;

            if (stream) {
                stream.getTracks().forEach((track) => track.stop());
                stream = null;
            }

            if (video instanceof HTMLVideoElement) {
                video.srcObject = null;
            }

            if (camera) delete camera.dataset.cameraPreview;

            if (previewCanvas instanceof HTMLCanvasElement) {
                previewCanvas.getContext('2d')?.clearRect(0, 0, previewCanvas.width, previewCanvas.height);
            }

            setCameraState('idle');
            setMessage(messageText('cameraIdle'));
        };

        const submitValue = async (value) => {
            const normalizedValue = String(value || '').trim();
            const now = Date.now();

            if (!normalizedValue || (normalizedValue === lastValue && now - lastSeenAt < 2200)) {
                return;
            }

            lastValue = normalizedValue;
            lastSeenAt = now;
            setMessage(messageText('cameraDetected'));

            const livewireComponent = component();

            if (!livewireComponent) {
                return;
            }

            try {
                await livewireComponent.set('scan_value', normalizedValue, false);
                await livewireComponent.call('scanStudent');
            } catch (_error) {
                setMessage(messageText('cameraError'));
            }
        };

        const loadFallbackReader = () => {
            fallbackReaderPromise ??= import('@zxing/browser')
                .then(({ BrowserMultiFormatReader }) => {
                    fallbackReader = new BrowserMultiFormatReader();

                    return fallbackReader;
                })
                .catch(() => null);

            return fallbackReaderPromise;
        };

        const drawVideoFrame = () => {
            if (!(video instanceof HTMLVideoElement) || !video.videoWidth || !video.videoHeight) {
                return false;
            }

            qrCanvas ??= usesCanvasPreview ? previewCanvas : document.createElement('canvas');

            const scale = Math.min(1, 960 / Math.max(video.videoWidth, video.videoHeight));
            const frameWidth = Math.max(1, Math.round(video.videoWidth * scale));
            const frameHeight = Math.max(1, Math.round(video.videoHeight * scale));

            if (qrCanvas.width !== frameWidth || qrCanvas.height !== frameHeight) {
                qrCanvas.width = frameWidth;
                qrCanvas.height = frameHeight;
                qrContext = qrCanvas.getContext('2d', { willReadFrequently: true });
            }

            if (!qrContext) {
                return false;
            }

            qrContext.drawImage(video, 0, 0, qrCanvas.width, qrCanvas.height);

            return true;
        };

        const decodeQrFromCanvas = () => {
            if (!drawVideoFrame()) {
                return '';
            }

            const imageData = qrContext.getImageData(0, 0, qrCanvas.width, qrCanvas.height);
            const code = jsQR(imageData.data, imageData.width, imageData.height, {
                inversionAttempts: 'attemptBoth',
            });

            return code?.data || '';
        };

        const detectCode = async () => {
            if (!(video instanceof HTMLVideoElement)) {
                return '';
            }

            if (detector) {
                try {
                    const codes = await detector.detect(video);

                    if (codes.length > 0) {
                        return codes[0].rawValue || '';
                    }
                } catch (_error) {
                    detector = null;
                }
            }

            const qrValue = decodeQrFromCanvas();

            if (qrValue) {
                return qrValue;
            }

            const now = Date.now();

            if (now - lastFallbackScanAt < 350 || !qrCanvas) {
                return '';
            }

            lastFallbackScanAt = now;

            const reader = fallbackReader || await loadFallbackReader();

            if (!reader) {
                return '';
            }

            try {
                return reader.decodeFromCanvas(qrCanvas)?.getText?.() || '';
            } catch (_error) {
                return '';
            }
        };

        const scanLoop = async () => {
            if (!scanning || !(video instanceof HTMLVideoElement) || video.readyState < 2) {
                if (scanning) {
                    requestAnimationFrame(scanLoop);
                }

                return;
            }

            const now = Date.now();

            if (usesCanvasPreview && now - lastPreviewPaintAt > 50) {
                lastPreviewPaintAt = now;
                drawVideoFrame();
            }

            if (now - lastFrameScanAt > 140) {
                lastFrameScanAt = now;

                try {
                    const value = await detectCode();

                    if (value) {
                        await submitValue(value);
                    }
                } catch (_error) {
                    setMessage(messageText('cameraError'));
                }
            }

            if (scanning) {
                requestAnimationFrame(scanLoop);
            }
        };

        startButton?.addEventListener('click', async () => {
            if (cameraDisabled || startButton.disabled || scanning) return;

            if (!navigator.mediaDevices?.getUserMedia) {
                setMessage(messageText('cameraNotSupported'), 'error');
                const manualEntry = root.querySelector('.attendance-scanner__manual');
                if (manualEntry) manualEntry.open = true;
                const studentPicker = root.querySelector('.attendance-scanner__manual-field .searchable-select__search--trigger, .attendance-scanner__manual-field .searchable-select__button')
                    || root.querySelector('#quick-attendance-student');
                studentPicker?.focus();

                return;
            }

            const session = ++cameraSession;
            setCameraState('starting');

            try {
                if (!(video instanceof HTMLVideoElement)) throw new Error('Camera preview is unavailable.');

                prepareInlineCameraVideo(video);
                if (camera) camera.dataset.cameraPreview = usesCanvasPreview ? 'canvas' : 'video';
                detector = null;

                if ('BarcodeDetector' in window) {
                    try {
                        detector = new window.BarcodeDetector({ formats: ['qr_code', 'code_39', 'code_128', 'ean_13', 'ean_8'] });
                    } catch (_error) {
                        detector = null;
                    }
                }

                const nextStream = await requestCameraStream(navigator.mediaDevices);
                if (session !== cameraSession || !root.isConnected) {
                    nextStream.getTracks().forEach((track) => track.stop());
                    return;
                }
                stream = nextStream;

                await attachCameraStream(video, stream);

                if (session !== cameraSession) return;
                scanning = true;
                setCameraState('running');
                setMessage(messageText('cameraRunning'));
                if (!detector) void loadFallbackReader();
                requestAnimationFrame(scanLoop);
            } catch (_error) {
                if (session !== cameraSession) return;
                stop();
                setMessage(messageText('cameraError'), 'error');
            }
        });

        stopButton?.addEventListener('click', stop);
        root.quickAttendanceStop = stop;
    });
}

function stopQuickAttendanceScanners() {
    document.querySelectorAll('[data-quick-attendance-scanner]').forEach((root) => {
        if (typeof root.quickAttendanceStop === 'function') {
            root.quickAttendanceStop();
        }
    });
}

document.addEventListener('DOMContentLoaded', initializeQuickAttendanceScanners);
document.addEventListener('livewire:navigated', initializeQuickAttendanceScanners);
document.addEventListener('livewire:commit', initializeQuickAttendanceScanners);
document.addEventListener('livewire:navigating', stopQuickAttendanceScanners);

async function writeAdminCopyText(text) {
    if (!text) {
        return;
    }

    if (navigator.clipboard?.writeText) {
        try {
            await navigator.clipboard.writeText(text);

            return;
        } catch (_error) {
            // Fall through to the textarea fallback.
        }
    }

    const textarea = document.createElement('textarea');
    textarea.value = text;
    textarea.setAttribute('readonly', 'readonly');
    textarea.style.position = 'fixed';
    textarea.style.top = '-9999px';
    textarea.style.opacity = '0';
    document.body.appendChild(textarea);
    textarea.focus();
    textarea.select();

    try {
        document.execCommand('copy');
    } finally {
        textarea.remove();
    }
}

document.addEventListener('admin-copy-text', (event) => {
    const text = typeof event.detail?.text === 'string'
        ? event.detail.text.trim()
        : '';

    if (!text) {
        return;
    }

    void writeAdminCopyText(text);
});

const activePdfUploads = new Map();
let pdfUploadListenersBound = false;

function livewireModelName(input) {
    const modelAttribute = Array.from(input.attributes).find((attribute) => (
        attribute.name === 'wire:model' || attribute.name.startsWith('wire:model.')
    ));

    return modelAttribute?.value || '';
}

function acceptsPdf(input) {
    return input instanceof HTMLInputElement
        && input.type === 'file'
        && (input.accept.toLowerCase().includes('pdf') || input.hasAttribute('data-pdf-upload'));
}

function selectedFilesIncludePdf(input) {
    return acceptsPdf(input) && Array.from(input.files || []).some((file) => (
        file.type.toLowerCase() === 'application/pdf' || file.name.toLowerCase().endsWith('.pdf')
    ));
}

function pdfUploadStatus(input) {
    const model = livewireModelName(input);
    const parent = input.parentElement;
    const hasNativeIndicator = parent && Array.from(parent.querySelectorAll('[wire\\:loading]')).some((indicator) => (
        !model || indicator.getAttribute('wire:target')?.split(',').map((target) => target.trim()).includes(model)
    ));

    if (hasNativeIndicator) {
        return null;
    }

    const existingStatus = input.parentElement?.querySelector(`[data-pdf-upload-status-for="${CSS.escape(model)}"]`);

    if (existingStatus) {
        return existingStatus;
    }

    const status = document.createElement('span');
    status.className = 'pdf-upload-status';
    status.dataset.pdfUploadStatusFor = model;
    status.setAttribute('role', 'status');
    status.setAttribute('aria-live', 'polite');
    status.hidden = true;

    const spinner = document.createElement('span');
    spinner.className = 'pdf-upload-spinner';
    spinner.setAttribute('aria-hidden', 'true');

    const label = document.createElement('span');
    label.textContent = document.body?.dataset.pdfUploadingLabel
        || (document.documentElement.lang.toLowerCase().startsWith('ar') ? 'جارٍ رفع ملف PDF…' : 'Uploading PDF…');

    status.append(spinner, label);
    input.insertAdjacentElement('afterend', status);

    return status;
}

function pdfSaveControls(form) {
    if (!(form instanceof HTMLFormElement)) {
        return [];
    }

    return Array.from(form.querySelectorAll('button, input[type="submit"]')).filter((control) => {
        if (control.matches('button[type="submit"], button:not([type]), input[type="submit"]')) {
            return true;
        }

        return /^(save|store|create|submit|import|finali[sz]e|update)/i.test(
            control.getAttribute('wire:click')?.trim() || '',
        );
    });
}

function formHasActivePdfUpload(form) {
    return Array.from(activePdfUploads.values()).some((activeForm) => activeForm === form);
}

function updatePdfUploadForm(form) {
    if (!(form instanceof HTMLFormElement)) {
        return;
    }

    const uploading = formHasActivePdfUpload(form);
    form.toggleAttribute('data-pdf-upload-active', uploading);
    form.setAttribute('aria-busy', uploading ? 'true' : 'false');

    pdfSaveControls(form).forEach((control) => {
        if (uploading && !control.disabled) {
            control.dataset.pdfUploadDisabled = 'true';
            control.disabled = true;
            control.setAttribute('aria-disabled', 'true');
        } else if (!uploading && control.dataset.pdfUploadDisabled === 'true') {
            delete control.dataset.pdfUploadDisabled;
            control.disabled = false;
            control.removeAttribute('aria-disabled');
        }
    });
}

function lockPdfUploadInput(input, state) {
    if (!acceptsPdf(input)) {
        return;
    }

    input.dataset.pdfUploadLockState = state;
    input.disabled = true;
    input.setAttribute('aria-disabled', 'true');
}

function unlockPdfUploadInput(input) {
    if (!acceptsPdf(input) || !input.dataset.pdfUploadLockState) {
        return;
    }

    delete input.dataset.pdfUploadLockState;
    input.disabled = false;
    input.removeAttribute('aria-disabled');
}

function clearPreviousPdfUploadErrors(input) {
    const model = livewireModelName(input);
    const scope = input.closest('form') || input.closest('[wire\\:id]');

    if (!model || !scope) {
        return;
    }

    scope.querySelectorAll('[data-pdf-upload-error-for]').forEach((error) => {
        if (error.dataset.pdfUploadErrorFor === model) {
            error.remove();
        }
    });
}

function setPdfUploadActive(input, active) {
    if (!acceptsPdf(input)) {
        return;
    }

    const previousForm = activePdfUploads.get(input);
    const form = input.closest('form');
    const status = pdfUploadStatus(input);

    if (active) {
        activePdfUploads.set(input, form);
        input.dataset.pdfUploadActive = 'true';
        input.setAttribute('aria-busy', 'true');

        if (status) {
            status.hidden = false;
        }
    } else {
        activePdfUploads.delete(input);
        delete input.dataset.pdfUploadActive;
        input.removeAttribute('aria-busy');

        if (status) {
            status.hidden = true;
        }
    }

    updatePdfUploadForm(previousForm);
    updatePdfUploadForm(form);
}

function initializePdfUploads() {
    // A successful attachment can replace its form with the receipt review popup.
    for (const [input, form] of activePdfUploads) {
        if (!input.isConnected) {
            activePdfUploads.delete(input);
            updatePdfUploadForm(form);
        }
    }

    document.querySelectorAll('input[type="file"]').forEach((input) => {
        if (acceptsPdf(input) && livewireModelName(input)) {
            pdfUploadStatus(input);

            if (input.dataset.pdfUploadLockState) {
                input.disabled = true;
                input.setAttribute('aria-disabled', 'true');
            }
        }
    });

    if (pdfUploadListenersBound) {
        return;
    }

    pdfUploadListenersBound = true;

    document.addEventListener('change', (event) => {
        const input = event.target;

        if (acceptsPdf(input) && livewireModelName(input)) {
            if ((input.files?.length || 0) > 0) {
                clearPreviousPdfUploadErrors(input);
            }

            const includesPdf = selectedFilesIncludePdf(input);

            if (!includesPdf) {
                unlockPdfUploadInput(input);
            }

            setPdfUploadActive(input, includesPdf);
        }
    }, true);

    document.addEventListener('livewire-upload-start', (event) => {
        if (selectedFilesIncludePdf(event.target)) {
            setPdfUploadActive(event.target, true);
            lockPdfUploadInput(event.target, 'uploading');
        }
    });

    document.addEventListener('livewire-upload-finish', (event) => {
        if (!selectedFilesIncludePdf(event.target)) {
            return;
        }

        setPdfUploadActive(event.target, false);
        lockPdfUploadInput(event.target, 'complete');
    });

    ['livewire-upload-error', 'livewire-upload-cancel'].forEach((eventName) => {
        document.addEventListener(eventName, (event) => {
            setPdfUploadActive(event.target, false);
            unlockPdfUploadInput(event.target);
        });
    });

    document.addEventListener('submit', (event) => {
        if (event.target instanceof HTMLFormElement && formHasActivePdfUpload(event.target)) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);

    document.addEventListener('click', (event) => {
        const control = event.target instanceof Element ? event.target.closest('button, input[type="submit"]') : null;
        const form = control?.closest('form');

        if (control && formHasActivePdfUpload(form) && pdfSaveControls(form).includes(control)) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);
}

document.addEventListener('DOMContentLoaded', initializePdfUploads);
document.addEventListener('livewire:navigated', initializePdfUploads);
document.addEventListener('livewire:commit', initializePdfUploads);


let dashboardCurriculumHotbarFrame = null;

function synchronizeDashboardCurriculumHotbarWidths() {
    dashboardCurriculumHotbarFrame = null;

    document.querySelectorAll('[data-dashboard-curriculum-hotbars]').forEach((hotbars) => {
        const groupNames = Array.from(hotbars.querySelectorAll('.dashboard-curriculum-hotbar__group'));

        if (!groupNames.length) {
            hotbars.style.removeProperty('--dashboard-curriculum-identity-width');

            return;
        }

        const widestGroupName = groupNames.reduce((widest, groupName) => {
            const range = document.createRange();

            range.selectNodeContents(groupName);

            return Math.max(widest, range.getBoundingClientRect().width);
        }, 0);

        hotbars.style.setProperty('--dashboard-curriculum-identity-width', `${Math.ceil(widestGroupName)}px`);
    });
}

function scheduleDashboardCurriculumHotbarWidthSync() {
    if (dashboardCurriculumHotbarFrame !== null) {
        window.cancelAnimationFrame(dashboardCurriculumHotbarFrame);
    }

    dashboardCurriculumHotbarFrame = window.requestAnimationFrame(synchronizeDashboardCurriculumHotbarWidths);
}

document.addEventListener('DOMContentLoaded', scheduleDashboardCurriculumHotbarWidthSync);
document.addEventListener('livewire:navigated', scheduleDashboardCurriculumHotbarWidthSync);
window.addEventListener('resize', scheduleDashboardCurriculumHotbarWidthSync, { passive: true });
document.fonts?.ready.then(scheduleDashboardCurriculumHotbarWidthSync);
document.addEventListener('livewire:initialized', () => {
    window.Livewire?.hook('morph.updated', ({ el }) => {
        if (el.matches?.('[data-dashboard-curriculum-hotbars]') || el.querySelector?.('[data-dashboard-curriculum-hotbars]')) {
            scheduleDashboardCurriculumHotbarWidthSync();
        }
    });

    window.Livewire?.hook('morph.added', ({ el }) => {
        if (el.matches?.('[data-dashboard-curriculum-hotbars]') || el.querySelector?.('[data-dashboard-curriculum-hotbars]')) {
            scheduleDashboardCurriculumHotbarWidthSync();
        }
    });
});

let dashboardLollipopNumberGapFrame = null;

function synchronizeDashboardLollipopNumberGap() {
    dashboardLollipopNumberGapFrame = null;

    document.querySelectorAll('[data-dashboard-lollipop-number-gap]').forEach((chart) => {
        const measure = chart.querySelector('.dashboard-lollipop-number-gap-measure');

        if (!measure) {
            chart.style.removeProperty('--dashboard-lollipop-number-gap');

            return;
        }

        const numberGap = measure.getBoundingClientRect().width * 0.75;

        chart.style.setProperty('--dashboard-lollipop-number-gap', `${numberGap}px`);
    });
}

function scheduleDashboardLollipopNumberGapSync() {
    if (dashboardLollipopNumberGapFrame !== null) {
        window.cancelAnimationFrame(dashboardLollipopNumberGapFrame);
    }

    dashboardLollipopNumberGapFrame = window.requestAnimationFrame(synchronizeDashboardLollipopNumberGap);
}

document.addEventListener('DOMContentLoaded', scheduleDashboardLollipopNumberGapSync);
document.addEventListener('livewire:navigated', scheduleDashboardLollipopNumberGapSync);
window.addEventListener('resize', scheduleDashboardLollipopNumberGapSync, { passive: true });
document.fonts?.ready.then(scheduleDashboardLollipopNumberGapSync);
document.addEventListener('livewire:initialized', () => {
    window.Livewire?.hook('morph.updated', ({ el }) => {
        if (el.matches?.('[data-dashboard-lollipop-number-gap]') || el.querySelector?.('[data-dashboard-lollipop-number-gap]')) {
            scheduleDashboardLollipopNumberGapSync();
        }
    });

    window.Livewire?.hook('morph.added', ({ el }) => {
        if (el.matches?.('[data-dashboard-lollipop-number-gap]') || el.querySelector?.('[data-dashboard-lollipop-number-gap]')) {
            scheduleDashboardLollipopNumberGapSync();
        }
    });
});

let curriculaIndexNameWidthFrame = null;

function synchronizeCurriculaCourseFilterWidths() {
    const measurer = document.createElement('span');

    measurer.style.position = 'fixed';
    measurer.style.insetInlineStart = '-10000px';
    measurer.style.visibility = 'hidden';
    measurer.style.pointerEvents = 'none';
    measurer.style.whiteSpace = 'nowrap';
    document.body.append(measurer);

    document.querySelectorAll('[data-curricula-index-course-filter]').forEach((filter) => {
        const select = filter.querySelector('select');
        const control = filter.querySelector('.searchable-select__search--trigger, .searchable-select__button');

        if (!(select instanceof HTMLSelectElement) || !(control instanceof HTMLElement)) {
            return;
        }

        const styles = window.getComputedStyle(control);

        measurer.style.fontFamily = styles.fontFamily;
        measurer.style.fontSize = styles.fontSize;
        measurer.style.fontStyle = styles.fontStyle;
        measurer.style.fontWeight = styles.fontWeight;
        measurer.style.letterSpacing = styles.letterSpacing;

        const widestOption = Array.from(select.options).reduce((widest, option) => {
            measurer.textContent = option.textContent?.trim() ?? '';

            return Math.max(widest, measurer.getBoundingClientRect().width);
        }, 0);

        // Allow for the trigger's two-sided padding, chevron, and a small
        // visual buffer beyond the widest course name.
        filter.style.setProperty('--curricula-course-filter-width', `${Math.ceil(widestOption + 68)}px`);
    });

    measurer.remove();
}

function synchronizeCurriculaIndexNameWidths() {
    curriculaIndexNameWidthFrame = null;

    synchronizeCurriculaCourseFilterWidths();

    document.querySelectorAll('[data-curricula-index-name-table]').forEach((table) => {
        const names = Array.from(table.querySelectorAll('[data-curricula-index-name]'));

        if (!names.length) {
            table.style.removeProperty('--curricula-index-name-width');

            return;
        }

        const widestName = names.reduce((widest, name) => {
            const range = document.createRange();

            range.selectNodeContents(name);

            return Math.max(widest, range.getBoundingClientRect().width);
        }, 0);

        table.style.setProperty('--curricula-index-name-width', `${Math.ceil(widestName)}px`);
    });
}

function scheduleCurriculaIndexNameWidthSync() {
    if (curriculaIndexNameWidthFrame !== null) {
        window.cancelAnimationFrame(curriculaIndexNameWidthFrame);
    }

    curriculaIndexNameWidthFrame = window.requestAnimationFrame(synchronizeCurriculaIndexNameWidths);
}

document.addEventListener('DOMContentLoaded', scheduleCurriculaIndexNameWidthSync);
document.addEventListener('livewire:navigated', scheduleCurriculaIndexNameWidthSync);
window.addEventListener('resize', scheduleCurriculaIndexNameWidthSync, { passive: true });
document.fonts?.ready.then(scheduleCurriculaIndexNameWidthSync);
document.addEventListener('livewire:initialized', () => {
    window.Livewire?.hook('morph.updated', ({ el }) => {
        if (
            el.matches?.('[data-curricula-index-name-table], [data-curricula-index-course-filter]')
            || el.querySelector?.('[data-curricula-index-name-table], [data-curricula-index-course-filter]')
        ) {
            scheduleCurriculaIndexNameWidthSync();
        }
    });

    window.Livewire?.hook('morph.added', ({ el }) => {
        if (
            el.matches?.('[data-curricula-index-name-table], [data-curricula-index-course-filter]')
            || el.querySelector?.('[data-curricula-index-name-table], [data-curricula-index-course-filter]')
        ) {
            scheduleCurriculaIndexNameWidthSync();
        }
    });
});

const curriculumResourceColumnRules = {
    index: { min: 64, max: 72 },
    name: { min: 212, max: 372 },
    author: { min: 128 },
    publisher: { min: 128 },
    edition: { min: 112 },
    year: { min: 52, max: 110 },
    book: { min: 80 },
    actions: { min: 72 },
};

const curriculumResourceColumnGrowWeights = {
    index: 0.05,
    name: 0.275,
    author: 0.16,
    publisher: 0.16,
    edition: 0.12,
    year: 0.055,
    book: 0.08,
    actions: 0.10,
};

let curriculumResourceColumnFrame = null;

function synchronizeCurriculumSubjectResourceColumns() {
    curriculumResourceColumnFrame = null;

    const tables = Array.from(document.querySelectorAll('[data-curriculum-subject-resource-grid]'));

    if (!tables.length) {
        return;
    }

    const columnNames = Object.keys(curriculumResourceColumnRules);
    const widths = columnNames.map((name) => curriculumResourceColumnRules[name].min);

    tables.forEach((table) => table.classList.add('curriculum-subject-resource-grid--measuring'));

    tables.forEach((table) => {
        table.querySelectorAll('tr').forEach((row) => {
            if (row.cells.length !== columnNames.length) {
                return;
            }

            Array.from(row.cells).forEach((cell, index) => {
                const rules = curriculumResourceColumnRules[columnNames[index]];
                const measuredWidth = Math.ceil(cell.getBoundingClientRect().width);
                const boundedWidth = rules.max ? Math.min(measuredWidth, rules.max) : measuredWidth;

                widths[index] = Math.max(widths[index], boundedWidth);
            });
        });
    });

    tables.forEach((table) => table.classList.remove('curriculum-subject-resource-grid--measuring'));

    const availableWidth = Math.max(...tables.map((table) => table.parentElement?.clientWidth || 0));
    const measuredTotal = widths.reduce((total, width) => total + width, 0);

    if (availableWidth > measuredTotal) {
        const extraWidth = availableWidth - measuredTotal;
        let distributedWidth = 0;

        columnNames.forEach((name, index) => {
            const addition = Math.floor(extraWidth * curriculumResourceColumnGrowWeights[name]);

            widths[index] += addition;
            distributedWidth += addition;
        });

        widths[columnNames.indexOf('name')] += extraWidth - distributedWidth;
    }

    const tableWidth = widths.reduce((total, width) => total + width, 0);

    tables.forEach((table) => {
        table.style.width = `${tableWidth}px`;
        table.style.minWidth = `${tableWidth}px`;

        columnNames.forEach((name, index) => {
            const column = table.querySelector(`[data-curriculum-resource-column="${name}"]`);

            if (column) {
                column.style.width = `${widths[index]}px`;
            }
        });
    });
}

function scheduleCurriculumSubjectResourceColumnSync() {
    if (curriculumResourceColumnFrame !== null) {
        window.cancelAnimationFrame(curriculumResourceColumnFrame);
    }

    curriculumResourceColumnFrame = window.requestAnimationFrame(synchronizeCurriculumSubjectResourceColumns);
}

document.addEventListener('DOMContentLoaded', scheduleCurriculumSubjectResourceColumnSync);
document.addEventListener('livewire:navigated', scheduleCurriculumSubjectResourceColumnSync);
window.addEventListener('resize', scheduleCurriculumSubjectResourceColumnSync, { passive: true });
document.addEventListener('livewire:initialized', () => {
    window.Livewire?.hook('morph.updated', ({ el }) => {
        if (el.matches?.('[data-curriculum-subject-resource-grid]') || el.querySelector?.('[data-curriculum-subject-resource-grid]')) {
            scheduleCurriculumSubjectResourceColumnSync();
        }
    });

    window.Livewire?.hook('morph.added', ({ el }) => {
        if (el.matches?.('[data-curriculum-subject-resource-grid]') || el.querySelector?.('[data-curriculum-subject-resource-grid]')) {
            scheduleCurriculumSubjectResourceColumnSync();
        }
    });
});
