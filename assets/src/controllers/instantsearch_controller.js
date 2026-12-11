import { Controller } from '@hotwired/stimulus';
import '../../styles/instantsearch.css';
import instantsearch from 'instantsearch.js';
import { searchBox, hits, stats, pagination, refinementList, currentRefinements, clearRefinements, sortBy, rangeInput, configure } from 'instantsearch.js/es/widgets';
import { createEngine } from '@tacman1123/twig-browser';
import { installSymfonyTwigAPI } from '@tacman1123/twig-browser/adapters/symfony';

/** InstantSearch widgets with a Symfony backend and client-rendered Twig hits. */
export default class extends Controller {
    static targets = ['query', 'hits', 'stats', 'pagination', 'current', 'clear', 'sort', 'facet', 'range', 'error', 'loading'];
    static values = { debounceMs: { type: Number, default: 300 }, searchAsYouType: { type: Boolean, default: true }, endpoint: String, name: String, template: String, sorts: Array, context: Object, rawJson: { type: Boolean, default: true }, cssClasses: Object, originLinks: { type: Boolean, default: true } };

    async connect() {
        this.disposed = false;
        this.pendingSearches = 0;
        // objectID -> hit as returned by the endpoint, for the {} raw-document dialog.
        this.rawHits = new Map();
        if (this.rawJsonValue) this.installRawJsonDialog();
        // A hit card is one big link: Turbo's hover prefetch would load every detail page the
        // pointer crosses (seconds of server time each). Clicks still go through Turbo.
        this.hitsTarget.dataset.turboPrefetch = 'false';
        if (this.originLinksValue) this.installOriginLinks();
        try {
            const [routes, response] = await Promise.all([
                import('router'), // the app's assets/router.js (symfony/ux-router)
                fetch(this.templateValue, { credentials: 'same-origin' }),
            ]);
            if (!response.ok) throw new Error('Could not load the result template.');
            const source = await response.text();
            if (this.disposed) return;
            const engine = createEngine();
            installSymfonyTwigAPI(engine, { pathGenerator: routes.path });
            engine.compileBlock('hit', source);
            const searchClient = {
                search: async (requests) => {
                    this.pendingSearches++;
                    this.updateLoading();
                    try {
                        const res = await fetch(this.endpointValue, {
                            method: 'POST', credentials: 'same-origin',
                            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                            body: JSON.stringify({ requests }),
                        });
                        if (!res.ok) throw new Error('Search is temporarily unavailable. Please try again.');
                        this.errorTarget.hidden = true;
                        return await res.json();
                    } finally {
                        this.pendingSearches--;
                        this.updateLoading();
                    }
                },
            };
            this.search = instantsearch({ indexName: this.nameValue, searchClient, routing: true, insights: false });
            this.search.on('error', ({ error }) => this.showError(error));
            this.search.on('render', () => {
                for (const node of this.rangeTargets) {
                    const inputs = node.querySelectorAll('input');
                    if (inputs[0]) inputs[0].setAttribute('aria-label', `${node.dataset.label || node.dataset.field} minimum`);
                    if (inputs[1]) inputs[1].setAttribute('aria-label', `${node.dataset.label || node.dataset.field} maximum`);
                }
            });
            const css = this.cssClassesFor();
            const widgets = [
                configure({ hitsPerPage: 24 }),
                searchBox({ queryHook: (query, search) => {
                    clearTimeout(this.queryTimer);
                    if (!this.searchAsYouTypeValue || !query || this.debounceMsValue <= 0) { search(query); return; }
                    this.queryTimer = setTimeout(() => { if (!this.disposed) search(query); }, Math.min(this.debounceMsValue, 2000));
                }, container: this.queryTarget, placeholder: 'Search this collection…', showSubmit: !this.searchAsYouTypeValue, searchAsYouType: this.searchAsYouTypeValue, showLoadingIndicator: true, templates: { submit: 'Search' }, cssClasses: css.searchBox }),
                hits({ container: this.hitsTarget, escapeHTML: false, cssClasses: css.hits, templates: {
                    item: (hit) => this.rawJsonButton(hit) + engine.renderBlock('hit', { hit, ...this.contextValue }),
                    empty: '<div class="empty"><p class="empty-title">No matches yet</p><p class="empty-subtitle text-secondary">Try a shorter query or clear a filter.</p></div>',
                } }),
                stats({ container: this.statsTarget, cssClasses: css.stats }),
                pagination({ container: this.paginationTarget, padding: 2, showFirst: false, showLast: false, cssClasses: css.pagination }),
                currentRefinements({ container: this.currentTarget, cssClasses: css.currentRefinements }),
                clearRefinements({ container: this.clearTarget, templates: { resetLabel: 'Clear filters' }, cssClasses: css.clearRefinements }),
                sortBy({ container: this.sortTarget, items: [{ value: this.nameValue, label: 'Relevance' }, ...this.sortsValue], cssClasses: css.sortBy }),
            ];
            for (const node of this.facetTargets) {
                // data-value-labels='{"true":"With images"}' names raw values (booleans, codes) for display.
                const names = node.dataset.valueLabels ? JSON.parse(node.dataset.valueLabels) : null;
                // data-searchable="true" adds a search box that asks the server (searchForFacetValues), so any
                // value is findable, not only the showMoreLimit most frequent. For facets with many values.
                const searchable = 'true' === node.dataset.searchable;
                widgets.push(refinementList({
                    container: node, attribute: node.dataset.field, limit: 8, showMore: true, showMoreLimit: 100,
                    sortBy: ['isRefined', 'count:desc', 'name:asc'], cssClasses: css.refinementList,
                    ...(searchable && { searchable: true, searchablePlaceholder: `Find ${(node.dataset.label || node.dataset.field).toLowerCase()}…` }),
                    ...(names && { transformItems: (items) => items.map((item) => ({ ...item, label: names[item.value] ?? item.label, highlighted: names[item.value] ?? item.highlighted })) }),
                }));
            }
            for (const node of this.rangeTargets) widgets.push(rangeInput({ container: node, attribute: node.dataset.field, precision: 0, cssClasses: css.rangeInput }));
            this.search.addWidgets(widgets);
            this.search.start();
        } catch (error) { this.showError(error); }
    }

    updateLoading() {
        const loading = this.pendingSearches > 0;
        this.hitsTarget.setAttribute('aria-busy', String(loading));
        if (this.hasLoadingTarget) {
            this.loadingTarget.hidden = !loading;
            this.hitsTarget.hidden = loading;
            if (this.hasPaginationTarget) this.paginationTarget.hidden = loading;
            if (this.hasStatsTarget) this.statsTarget.hidden = loading;
        }
    }

    /**
     * Tabler/Bootstrap classes for every widget, so no app has to restyle `.ais-*`. Apps override per widget with
     * `cssClassesValue` (merged over these; the stock `ais-*` class names are always kept as hooks).
     * The two `survos-*` classes live in the bundle's instantsearch.css.
     */
    cssClassesFor() {
        const defaults = {
            searchBox: { form: 'm-0', input: 'form-control' },
            hits: { list: 'row row-cards list-unstyled m-0', item: 'col-12 col-md-6 col-xl-4 position-relative', emptyRoot: 'py-4' },
            stats: { text: 'text-secondary small' },
            pagination: { list: 'pagination justify-content-center m-0', item: 'page-item', link: 'page-link', selectedItem: 'active', disabledItem: 'disabled' },
            currentRefinements: { label: 'd-none', list: 'list-unstyled d-flex flex-wrap gap-1 m-0', item: 'badge bg-blue-lt d-inline-flex align-items-center gap-1', category: 'd-inline-flex align-items-center gap-1', delete: 'btn-close ms-1' },
            clearRefinements: { button: 'btn btn-sm btn-outline-secondary', disabledButton: 'disabled' },
            sortBy: { select: 'form-select form-select-sm' },
            refinementList: { searchableRoot: 'mb-2', searchableInput: 'form-control form-control-sm', searchableSubmit: 'd-none', searchableReset: 'd-none', searchableLoadingIndicator: 'd-none', noResults: 'text-secondary small', list: 'list-unstyled survos-facet-list m-0', item: 'py-1', label: 'd-flex align-items-center gap-2 mb-0', checkbox: 'form-check-input m-0 flex-shrink-0', labelText: 'form-check-label text-truncate', count: 'badge bg-secondary-lt ms-auto', showMore: 'btn btn-link btn-sm p-0 mt-1' },
            rangeInput: { form: 'd-flex align-items-center gap-1', label: 'flex-fill m-0', input: 'form-control form-control-sm survos-range-input', submit: 'btn btn-sm btn-outline-secondary' },
        };
        const overrides = this.cssClassesValue || {};
        return Object.fromEntries(Object.entries(defaults).map(([widget, map]) => [widget, { ...map, ...(overrides[widget] || {}) }]));
    }

    /**
     * Result links remember the search they came from: the current path and query go on the link as `in`, and the
     * opened page's breadcrumb (tabler-bundle) starts with a way back to exactly this search. Instantsearch rewrites
     * the URL as you type, so it is read when the link is about to be used (pointer down, keyboard focus, context
     * menu), not when the hit is rendered. The token is base64url of the path and query, as NavigationOrigin expects.
     */
    installOriginLinks() {
        this.onOriginIntent = (event) => {
            const link = event.target.closest?.('a[href]');
            if (!link || !this.hitsTarget.contains(link)) return;
            const url = new URL(link.href, location.href);
            const here = location.pathname + location.search;
            if (url.origin !== location.origin || url.searchParams.has('in') || here.length > 600) return;
            let binary = '';
            for (const byte of new TextEncoder().encode(here)) binary += String.fromCharCode(byte);
            url.searchParams.set('in', btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, ''));
            link.setAttribute('href', url.pathname + url.search + url.hash);
        };
        for (const type of ['pointerdown', 'focusin', 'contextmenu']) this.element.addEventListener(type, this.onOriginIntent, true);
    }

    /** The indexed document is what explains a card: a missing image is usually a missing field. */
    installRawJsonDialog() {
        if (!document.getElementById('survos-search-raw-json-style')) {
            const style = document.createElement('style');
            style.id = 'survos-search-raw-json-style';
            style.textContent = '.survos-raw-json-btn{position:absolute;top:.25rem;right:.25rem;z-index:2;font:600 .75rem/1 ui-monospace,monospace;padding:.2rem .35rem;border:1px solid #0003;border-radius:.25rem;background:#fffc;color:#333;cursor:pointer;opacity:.55}'
                + '.survos-raw-json-btn:hover,.survos-raw-json-btn:focus-visible{opacity:1}'
                + '.survos-raw-json{width:min(56rem,calc(100vw - 2rem));max-height:85vh;padding:0;border:1px solid #0003;border-radius:.5rem}'
                + '.survos-raw-json header{display:flex;gap:.5rem;align-items:center;padding:.5rem .75rem;border-bottom:1px solid #0002;position:sticky;top:0;background:inherit}'
                + '.survos-raw-json header strong{flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}'
                + '.survos-raw-json [data-body]{overflow:auto;max-height:calc(85vh - 3rem)}'
                + '.survos-raw-json pre{margin:0;padding:.75rem;font-size:.8rem;white-space:pre-wrap;word-break:break-word}';
            document.head.append(style);
        }
        this.rawDialog = document.createElement('dialog');
        this.rawDialog.className = 'survos-raw-json';
        this.rawDialog.innerHTML = '<header><strong></strong><button type="button" data-close aria-label="Close">✕</button></header><div data-body></div>';
        this.rawDialog.addEventListener('click', (event) => {
            if (event.target === this.rawDialog || event.target.closest('[data-close]')) this.rawDialog.close();
        });
        this.element.append(this.rawDialog);
        this.onRawJsonClick = async (event) => {
            const button = event.target.closest('.survos-raw-json-btn');
            if (!button || !this.element.contains(button)) return;
            event.preventDefault();
            event.stopPropagation();
            const hit = this.rawHits.get(button.dataset.objectId);
            if (!hit) return;
            this.rawDialog.querySelector('strong').textContent = `${this.nameValue} · ${button.dataset.objectId}`;
            const body = this.rawDialog.querySelector('[data-body]');
            body.textContent = 'Loading…';
            if (!this.rawDialog.open) this.rawDialog.showModal();
            body.replaceChildren(await this.jsonView(hit));
        };
        this.element.addEventListener('click', this.onRawJsonClick);
    }

    /** The json-viewer widget meili-bundle used; plain <pre> when the app has not installed it. */
    async jsonView(data) {
        this.jsonViewerReady ??= import('@andypf/json-viewer').then(() => true, () => false);
        if (await this.jsonViewerReady) {
            const viewer = document.createElement('andypf-json-viewer');
            Object.assign(viewer, { expanded: 1, indent: 2, showDataTypes: false, theme: 'monokai', showToolbar: true, showSize: true, showCopy: true, expandIconType: 'square' });
            viewer.data = data;
            return viewer;
        }
        const pre = document.createElement('pre');
        pre.textContent = JSON.stringify(data, null, 2);
        return pre;
    }

    rawJsonButton(hit) {
        if (!this.rawJsonValue) return '';
        // Drop InstantSearch's own bookkeeping (__position, __queryID) so the dialog shows only the response.
        const raw = Object.fromEntries(Object.entries(hit).filter(([key]) => !key.startsWith('__')));
        const id = String(hit.objectID);
        this.rawHits.set(id, raw);
        const attr = id.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;');
        return `<button type="button" class="survos-raw-json-btn" data-object-id="${attr}" title="Show the indexed document">{}</button>`;
    }

    showError(error) {
        this.errorTarget.textContent = error.message;
        this.errorTarget.hidden = false;
    }

    disconnect() {
        clearTimeout(this.queryTimer);
        this.disposed = true;
        this.search?.dispose();
        if (this.onRawJsonClick) this.element.removeEventListener('click', this.onRawJsonClick);
        if (this.onOriginIntent) for (const type of ['pointerdown', 'focusin', 'contextmenu']) this.element.removeEventListener(type, this.onOriginIntent, true);
        this.rawDialog?.remove();
    }
}
