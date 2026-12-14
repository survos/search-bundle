import { Controller } from '@hotwired/stimulus';
import { getComponent } from '@symfony/ux-live-component';

class controller extends Controller {
    static targets = ['modeTab', 'modePanel', 'smartError'];

    async selectSearchTab(event) {
        let tab = event.currentTarget;
        if (event.type === 'keydown') {
            const keys = ['ArrowLeft', 'ArrowRight', 'Home', 'End'];
            if (!keys.includes(event.key)) return;
            event.preventDefault();
            const current = this.modeTabTargets.indexOf(tab);
            const next = event.key === 'Home' ? 0 : event.key === 'End' ? this.modeTabTargets.length - 1
                : (current + (event.key === 'ArrowRight' ? 1 : -1) + this.modeTabTargets.length) % this.modeTabTargets.length;
            tab = this.modeTabTargets[next];
        }
        const mode = tab.dataset.searchTab;
        // Update both the live prop and the DOM in either direction. Otherwise an
        // unsent semantic-tab change can survive the return-to-keywords response.
        this.component.set('searchTab', mode);
        this.modeTabTargets.forEach((item) => {
            const active = item.dataset.searchTab === mode;
            item.classList.toggle('active', active);
            item.setAttribute('aria-selected', active ? 'true' : 'false');
            item.tabIndex = active ? 0 : -1;
        });
        this.modePanelTargets.forEach((panel) => { panel.hidden = panel.dataset.searchPanel !== mode; });
        if (mode === 'lexical') {
            await this.component.action('clearSmartSearch');
        }
        // Selecting Smart Search only changes tabs; its draft waits for Search.
        const selected = this.modeTabTargets.find((item) => item.dataset.searchTab === mode);
        selected?.focus();
    }
    async submitSmartSearch(event) {
        event.preventDefault();
        const form = event.currentTarget;
        const description = form.elements.description.value.trim();
        if (!description || !form.reportValidity()) return;
        const button = form.querySelector('[type="submit"]');
        button.disabled = true;
        const errorTarget = form.querySelector('[data-smart-error]') ?? this.smartErrorTarget;
        errorTarget.hidden = true;
        try {
            const component = await getComponent(this.element);
            await component.action('submitSmartSearch', { description, mode: form.dataset.searchMode ?? 'semantic' });
        } catch (error) {
            errorTarget.hidden = false;
        } finally {
            button.disabled = false;
        }
    }

    async initialize() {
        this.component = await getComponent(this.element);
    }
    connect() {
        window.addEventListener('ux-search:url:update', this.handleHistoryUpdate);
    }
    handleHistoryUpdate = (event) => {
        const customEvent = event;
        this.updateUrl(customEvent.detail.url);
    };
    async updateFacetRange(event) {
        const { property, rangeMin, rangeMax } = event.params;
        const form = event.currentTarget;
        const isDate = form.querySelector(`[name="${property}-min"]`)?.type === 'date';
        const { min, max } = isDate
            ? this.getDateRangeValues(form, property)
            : this.getRangeValues(form, property, parseFloat(rangeMin), parseFloat(rangeMax));
        await this.component.action('updateFacetRange', { property, min, max });
    }
    toggleFacetCollapse(event) {
        if (event instanceof KeyboardEvent && event.key === ' ') {
            event.preventDefault();
        }
        const trigger = event.currentTarget;
        const facet = trigger?.closest('[data-ux-search-facet-collapsed]');
        if (!facet) {
            return;
        }
        const isCollapsed = facet.dataset.uxSearchFacetCollapsed === 'true';
        const isNextCollapsed = !isCollapsed;
        facet.dataset.uxSearchFacetCollapsed = isNextCollapsed ? 'true' : 'false';
        const panel = facet.querySelector('[data-ux-search-facet-panel]');
        if (panel) {
            panel.hidden = isNextCollapsed;
        }
        facet.querySelectorAll('[data-ux-search-facet-toggle]').forEach((toggle) => {
            toggle.setAttribute('aria-expanded', isNextCollapsed ? 'false' : 'true');
        });
        const label = facet.querySelector('[data-ux-search-facet-label]');
        if (label) {
            label.textContent = isNextCollapsed
                ? facet.dataset.uxSearchFacetExpandLabel ?? ''
                : facet.dataset.uxSearchFacetCollapseLabel ?? '';
        }
    }
    // A date facet sends its days as typed (Y-m-d); the server reads them as dates.
    getDateRangeValues(form, property) {
        const data = new FormData(form);
        const value = (suffix) => data.get(`${property}-${suffix}`) || null;
        return { min: value('min'), max: value('max') };
    }
    getRangeValues(form, property, rangeMin, rangeMax) {
        const data = new FormData(form);
        const getValue = (suffix) => {
            const value = data.get(`${property}-${suffix}`);
            return value?.length ? Number(value) : null;
        };
        const min = getValue('min');
        const max = getValue('max');
        return {
            min: typeof min === 'number' ? (min > rangeMin ? min : null) : null,
            max: typeof max === 'number' ? (max < rangeMax ? max : null) : null,
        };
    }
    updateUrl(url) {
        Promise.resolve().then(() => {
            const target = new URL(url, window.location.href);
            const relative = target.pathname + target.search + target.hash;
            const current = window.location.pathname + window.location.search + window.location.hash;
            if (current !== relative) {
                history.replaceState(history.state, '', relative);
            }
        });
    }
    disconnect() {
        window.removeEventListener('ux-search:url:update', this.handleHistoryUpdate);
    }
}

export { controller as default };
