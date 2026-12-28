import './product-catalog.js';
import './journal-entry.js';
import './master-catalog.js';
import './customer-import.js';
import './warehouse-assignments.js';
import './opening-stock.js';
import './trade-order-preview.js';
import './trade-order-list.js';
import './trade-order-workspace.js';
import './trade-fulfilment-workspace.js';
import './supplier-bill-quantities.js';
import './user-administration.js';
import './erp-auth-portal.js';
import './user-permissions.js';
import './stock-valuation.js';
import './commercial-settlements.js';
import './accounting-vouchers.js';

const navigation = document.querySelector('#preview-navigation');
const menuToggle = document.querySelector('.menu-toggle');
const menuClose = document.querySelector('.menu-close');
const backdrop = document.querySelector('.nav-backdrop');
const workspace = document.querySelector('.workspace');

if (navigation && menuToggle && menuClose && backdrop && workspace) {
    const mobileLayout = window.matchMedia('(max-width: 1023px)');
    const focusableItems = () => [...navigation.querySelectorAll('a[href], button:not([hidden])')];
    let menuOpen = false;

    const setMenuOpen = (open, restoreFocus = true) => {
        menuOpen = open && mobileLayout.matches;
        document.body.classList.toggle('nav-open', menuOpen);
        menuToggle.setAttribute('aria-expanded', String(menuOpen));
        backdrop.hidden = !menuOpen;
        workspace.inert = menuOpen;
        navigation.inert = mobileLayout.matches && !menuOpen;
        if (menuOpen) {
            menuClose.focus();
        } else if (restoreFocus && mobileLayout.matches) {
            menuToggle.focus();
        }
    };

    const updateLayout = () => {
        menuToggle.hidden = !mobileLayout.matches;
        menuClose.hidden = !mobileLayout.matches;
        setMenuOpen(false, false);
        if (mobileLayout.matches && navigation.contains(document.activeElement)) {
            menuToggle.focus();
        } else if (!mobileLayout.matches && document.activeElement === menuToggle) {
            navigation.querySelector('[aria-current="page"]')?.focus();
        }
    };

    document.body.classList.add('nav-enhanced');
    menuToggle.addEventListener('click', () => setMenuOpen(!menuOpen));
    menuClose.addEventListener('click', () => setMenuOpen(false));
    backdrop.addEventListener('click', () => setMenuOpen(false));
    document.addEventListener('keydown', (event) => {
        if (!menuOpen) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            setMenuOpen(false);
        }
        if (event.key === 'Tab') {
            const items = focusableItems();
            const first = items[0];
            const last = items[items.length - 1];
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        }
    });
    mobileLayout.addEventListener('change', updateLayout);
    updateLayout();
}

document.querySelectorAll('[data-master-draft]').forEach((workspace) => {
    const fields = [...workspace.querySelectorAll('[data-draft-field]')];
    const status = workspace.querySelector('[data-draft-status]');
    const result = workspace.querySelector('[data-draft-result]');
    const summary = workspace.querySelector('[data-draft-summary]');
    const review = workspace.querySelector('[data-draft-review]');
    const clear = workspace.querySelector('[data-draft-clear]');
    if (!fields.length || !status || !result || !summary || !review || !clear) return;

    const clearErrors = () => fields.forEach((field) => {
        field.removeAttribute('aria-invalid');
        const error = workspace.querySelector(`[data-field-error="${field.dataset.draftField}"]`);
        if (error) { error.hidden = true; error.textContent = ''; }
    });
    fields.forEach((field) => field.addEventListener('input', () => {
        result.hidden = true;
        summary.replaceChildren();
        clearErrors();
        status.textContent = 'Draft changed — review again. Not saved.';
    }));
    review.addEventListener('click', () => {
        clearErrors();
        result.hidden = true;
        summary.replaceChildren();
        const invalid = fields.filter((field) => field.dataset.required === 'true' && !field.value.trim());
        invalid.forEach((field) => {
            field.setAttribute('aria-invalid', 'true');
            const error = workspace.querySelector(`[data-field-error="${field.dataset.draftField}"]`);
            if (error) { error.textContent = `${field.dataset.label} লিখুন।`; error.hidden = false; }
        });
        if (invalid.length || fields.every((field) => !field.value.trim())) {
            status.textContent = 'Draft review করা যায়নি। প্রয়োজনীয় তথ্য লিখুন।';
            (invalid[0] || fields[0]).focus();
            return;
        }
        fields.forEach((field) => {
            const label = document.createElement('dt');
            const value = document.createElement('dd');
            label.textContent = field.dataset.label;
            value.textContent = field.value || 'Not provided';
            summary.append(label, value);
        });
        result.hidden = false;
        status.textContent = 'Draft reviewed locally. Database-এ save হয়নি; uniqueness ও permissions যাচাই হয়নি।';
        result.focus();
    });
    clear.addEventListener('click', () => {
        fields.forEach((field) => { field.value = ''; });
        clearErrors();
        summary.replaceChildren();
        result.hidden = true;
        status.textContent = 'Draft cleared. কোনো saved record পরিবর্তন হয়নি।';
        fields[0].focus();
    });
    fields.forEach((field) => { field.disabled = false; });
    review.disabled = false;
    clear.disabled = false;
    status.textContent = 'Draft ready — শুধু এই page-এ থাকবে, save হবে না।';
});
