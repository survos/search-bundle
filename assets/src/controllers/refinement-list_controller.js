import { Controller } from '@hotwired/stimulus';

class default_1 extends Controller {
    static values = {
        limit: Number,
        isShowingMore: {
            type: Boolean,
            default: false,
        },
        showMoreLabel: String,
        showLessLabel: String,
        isSearching: {
            type: Boolean,
            default: false,
        },
        valueType: {
            type: String,
            default: 'auto',
        },
        // Signed facet values endpoint; empty when the rendered list is the whole facet.
        facetSearchUrl: {
            type: String,
            default: '',
        },
        facetSearchState: {
            type: Object,
            default: {},
        },
        property: String,
        searchLimit: {
            type: Number,
            default: 20,
        },
    };
    static targets = [
        'toggle',
        'searchInput',
        'list',
        'item',
        'label',
        'count',
        'sort',
        'sortOption',
        'sortChoice',
        'sortToggle',
        'sortIcon',
        'noResults',
        'remoteList',
    ];
    searchTimer = null;
    searchAbort = null;
    mutationObserver;
    sortOptionsFrame = null;
    initialize() {
        this.mutationObserver = new MutationObserver(this.handleMutation);
    }
    connect() {
        this.mutationObserver.observe(this.element, {
            childList: true,
        });
        this.configureSortOptions();
        this.sort();
    }
    handleMutation = () => {
        this.updateToggleLabel();
    };
    sortTargetConnected() {
        this.scheduleSortOptionsConfiguration();
    }
    sortOptionTargetConnected() {
        this.scheduleSortOptionsConfiguration();
    }
    sortChoiceTargetConnected() {
        this.scheduleSortOptionsConfiguration();
    }
    labelTargetConnected() {
        this.scheduleSortOptionsConfiguration();
    }
    isShowingMoreValueChanged() {
        // Classes, not the value's data attribute: the stylesheet cannot know the controller's
        // derived identifier (survos--search-bundle--…), and a hard-coded one silently broke show-more.
        this.element.classList.toggle('ux-search-refinement-list--showing-more', this.isShowingMoreValue);
        this.updateToggleLabel();
    }
    isSearchingValueChanged() {
        this.element.classList.toggle('ux-search-refinement-list--searching', this.isSearchingValue);
    }
    toggleShowMore() {
        this.isShowingMoreValue = !this.isShowingMoreValue;
    }
    search() {
        if (!this.hasSearchInputTarget)
            return;
        if (this.facetSearchUrlValue && this.hasRemoteListTarget) {
            this.remoteSearch(this.searchInputTarget.value.trim());
            return;
        }
        this.localSearch();
    }
    localSearch() {
        const query = this.normalize(this.searchInputTarget.value);
        this.isSearchingValue = query.length > 0;
        if (this.hasToggleTarget) {
            this.toggleTarget.hidden = this.isSearchingValue;
        }
        let matchingItems = 0;
        this.itemTargets.forEach((item, index) => {
            const label = this.labelTargets[index]?.textContent ?? '';
            const isMatching = this.normalize(label).includes(query);
            if (isMatching) {
                matchingItems++;
            }
            item.classList.toggle('ux-search-refinement-list__item--hidden', !isMatching);
        });
        this.updateNoResults(this.isSearchingValue && matchingItems === 0);
    }
    remoteSearch(text) {
        window.clearTimeout(this.searchTimer);
        this.searchAbort?.abort();
        if ('' === text) {
            this.isSearchingValue = false;
            this.showRemote(false);
            this.updateNoResults(false);
            return;
        }
        this.searchTimer = window.setTimeout(() => this.fetchFacetValues(text), 200);
    }
    async fetchFacetValues(text) {
        this.searchAbort = new AbortController();
        const state = this.facetSearchStateValue || {};
        try {
            const response = await fetch(this.facetSearchUrlValue, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify({ ...state, property: this.propertyValue, q: text, limit: this.searchLimitValue }),
                signal: this.searchAbort.signal,
            });
            if (!response.ok) {
                throw new Error(`Facet search failed: ${response.status}`);
            }
            const data = await response.json();
            this.renderRemote(Array.isArray(data.values) ? data.values : []);
        }
        catch (error) {
            if ('AbortError' === error?.name)
                return;
            console.warn(error);
            // The server could not search this facet: filter what is rendered instead.
            this.showRemote(false);
            this.localSearch();
        }
    }
    renderRemote(values) {
        const list = this.remoteListTarget;
        list.replaceChildren();
        values.forEach((facetValue, index) => {
            const value = String(facetValue.value);
            const id = `${this.propertyValue}-remote-${index}`;
            const item = document.createElement('li');
            item.className = 'ux-search-refinement-list__item' + (facetValue.checked ? ' ux-search-refinement-list__item--checked' : '');
            const input = document.createElement('input');
            input.className = 'ux-search-refinement-list__input';
            input.type = 'checkbox';
            input.id = id;
            input.value = value;
            input.checked = !!facetValue.checked;
            // The same LiveComponent action the server-rendered checkboxes use.
            input.dataset.action = 'live#action';
            input.dataset.liveActionParam = 'toggleFacetTerm';
            input.dataset.livePropertyParam = this.propertyValue;
            input.dataset.liveValueParam = value;
            const label = document.createElement('label');
            label.className = 'ux-search-refinement-list__label';
            label.htmlFor = id;
            const text = document.createElement('span');
            text.className = 'ux-search-refinement-list__label-text';
            text.textContent = facetValue.label ?? value;
            const details = Object.values(facetValue.details ?? {}).filter((detail) => detail !== null && detail !== '');
            if (details.length > 0) {
                const small = document.createElement('small');
                small.className = 'ux-search-refinement-list__details text-secondary';
                small.textContent = ' ' + details.join(' · ');
                text.append(small);
            }
            const count = document.createElement('span');
            count.className = 'ux-search-refinement-list__count';
            count.textContent = Number(facetValue.count).toLocaleString();
            label.append(text, count);
            item.append(input, label);
            list.append(item);
        });
        this.isSearchingValue = true;
        this.showRemote(true);
        this.updateNoResults(0 === values.length);
    }
    showRemote(isVisible) {
        if (!this.hasRemoteListTarget)
            return;
        this.remoteListTarget.hidden = !isVisible;
        this.listTarget.hidden = isVisible;
        if (this.hasToggleTarget) {
            this.toggleTarget.hidden = isVisible;
        }
    }
    selectSort(event) {
        if (!this.hasSortTarget)
            return;
        const choice = event.currentTarget;
        const value = choice.dataset.sortValue;
        if (!value)
            return;
        this.sortTarget.value = value;
        this.sort();
    }
    sort() {
        if (!this.hasSortTarget)
            return;
        const sortValue = this.sortTarget.value;
        const valueType = this.getValueType();
        const items = [...this.itemTargets];
        items.sort((itemA, itemB) => {
            const indexA = this.itemTargets.indexOf(itemA);
            const indexB = this.itemTargets.indexOf(itemB);
            // Selected values first, whatever the sort (InstantSearch's isRefined).
            const checkedA = itemA.classList.contains('ux-search-refinement-list__item--checked');
            const checkedB = itemB.classList.contains('ux-search-refinement-list__item--checked');
            if (checkedA !== checkedB) {
                return checkedA ? -1 : 1;
            }
            if ('count_asc' === sortValue || 'count_desc' === sortValue) {
                const countA = this.getCount(indexA);
                const countB = this.getCount(indexB);
                return 'count_asc' === sortValue ? countA - countB : countB - countA;
            }
            return this.compareValues(this.getLabel(indexA), this.getLabel(indexB), valueType, sortValue.endsWith('_desc'));
        });
        items.forEach((item) => this.listTarget.append(item));
        this.updateLimitedItems();
        this.search();
        this.updateSortToggle();
    }
    updateToggleLabel() {
        if (!this.hasToggleTarget)
            return;
        this.toggleTarget.innerHTML = this.isShowingMoreValue ? this.showLessLabelValue : this.showMoreLabelValue;
    }
    updateNoResults(isVisible) {
        if (!this.hasNoResultsTarget)
            return;
        this.noResultsTarget.hidden = !isVisible;
    }
    configureSortOptions() {
        if (!this.hasSortTarget)
            return;
        const valueType = this.getValueType();
        this.sortOptionTargets.forEach((option) => {
            option.hidden = option.dataset.valueType !== valueType;
        });
        this.sortChoiceTargets.forEach((choice) => {
            const choiceValueType = choice.dataset.valueType;
            const isHidden = !!choiceValueType && choiceValueType !== valueType;
            choice.hidden = isHidden;
            choice.classList.toggle('d-none', isHidden);
            choice.setAttribute('aria-hidden', isHidden ? 'true' : 'false');
        });
        if (this.sortTarget.selectedOptions[0]?.hidden) {
            this.sortTarget.value = 'count_desc';
        }
        this.updateSortToggle();
    }
    updateSortToggle() {
        if (!this.hasSortTarget || !this.hasSortToggleTarget)
            return;
        const selectedValue = this.sortTarget.value;
        const selectedChoice = this.sortChoiceTargets.find((choice) => choice.dataset.sortValue === selectedValue);
        const selectedLabel = selectedChoice?.dataset.sortLabel ?? this.sortTarget.selectedOptions[0]?.textContent?.trim() ?? '';
        const selectedIcon = selectedChoice?.querySelector('[data-sort-icon]');
        this.sortToggleTarget.title = selectedLabel;
        this.sortToggleTarget.setAttribute('aria-label', selectedLabel);
        this.sortChoiceTargets.forEach((choice) => {
            const isSelected = choice.dataset.sortValue === selectedValue;
            choice.classList.toggle('active', isSelected);
            choice.setAttribute('aria-selected', isSelected ? 'true' : 'false');
        });
        if (this.hasSortIconTarget && selectedIcon) {
            this.sortIconTarget.innerHTML = selectedIcon.innerHTML;
        }
    }
    scheduleSortOptionsConfiguration() {
        if (this.sortOptionsFrame !== null)
            return;
        this.sortOptionsFrame = window.requestAnimationFrame(() => {
            this.sortOptionsFrame = null;
            this.configureSortOptions();
        });
    }
    updateLimitedItems() {
        // Selected values stay visible whatever their rank.
        this.itemTargets.forEach((item, index) => {
            item.classList.toggle('ux-search-refinement-list__item--exceed-limit', index >= this.limitValue && !item.classList.contains('ux-search-refinement-list__item--checked'));
        });
    }
    getValueType() {
        const configuredValueType = this.normalize(this.valueTypeValue || 'auto');
        if (['date', 'number', 'string'].includes(configuredValueType)) {
            return configuredValueType;
        }
        return this.guessValueType();
    }
    guessValueType() {
        const labels = this.labelTargets.map((label) => (label.textContent ?? '').trim()).filter((label) => label.length > 0);
        if (labels.length > 0 && labels.every((label) => /^\d{4}$/.test(label))) {
            return 'date';
        }
        if (labels.length > 0 && labels.every((label) => this.parseNumber(label) !== null)) {
            return 'number';
        }
        if (labels.length > 0 && labels.every((label) => this.parseDate(label) !== null)) {
            return 'date';
        }
        return 'string';
    }
    compareValues(valueA, valueB, valueType, descending) {
        let comparison;
        if ('date' === valueType) {
            comparison = (this.parseDate(valueA) ?? 0) - (this.parseDate(valueB) ?? 0);
        }
        else if ('number' === valueType) {
            comparison = (this.parseNumber(valueA) ?? 0) - (this.parseNumber(valueB) ?? 0);
        }
        else {
            comparison = valueA.localeCompare(valueB, undefined, { numeric: true, sensitivity: 'base' });
        }
        return descending ? comparison * -1 : comparison;
    }
    getLabel(index) {
        return this.labelTargets[index]?.textContent?.trim() ?? '';
    }
    getCount(index) {
        return Number.parseFloat((this.countTargets[index]?.textContent ?? '').replace(/[^\d.-]/g, '')) || 0;
    }
    parseNumber(value) {
        const normalizedValue = value.trim().replace(/,/g, '');
        if (!/^-?\d+(\.\d+)?$/.test(normalizedValue)) {
            return null;
        }
        return Number.parseFloat(normalizedValue);
    }
    parseDate(value) {
        const normalizedValue = value.trim();
        if (/^\d{4}$/.test(normalizedValue)) {
            return Date.UTC(Number.parseInt(normalizedValue, 10), 0, 1);
        }
        const timestamp = Date.parse(normalizedValue);
        return Number.isNaN(timestamp) ? null : timestamp;
    }
    normalize(value) {
        return value.trim().toLocaleLowerCase();
    }
    disconnect() {
        window.clearTimeout(this.searchTimer);
        this.searchAbort?.abort();
        if (this.sortOptionsFrame !== null) {
            window.cancelAnimationFrame(this.sortOptionsFrame);
            this.sortOptionsFrame = null;
        }
        this.mutationObserver.disconnect();
    }
}

export { default_1 as default };
