(function () {
    'use strict';

    /**
     * @typedef {{
     *   buildDataset: (db: *, breeding: *) => *,
     *   findRoute: (dataset: *, request: *) => *
     * }} PalworldBreedingUiEngine
     */

    const form = /** @type {HTMLFormElement} */ (document.getElementById('palworld-form'));
    if (!form) return;

    const controls = /** @type {HTMLFieldSetElement} */ (document.getElementById('palworld-controls'));
    const loadStatus = /** @type {HTMLElement} */ (document.getElementById('palworld-load-status'));
    const routeStatus = /** @type {HTMLElement} */ (document.getElementById('palworld-route-status'));
    const routeHeading = /** @type {HTMLElement} */ (document.getElementById('palworld-results-title'));
    const tree = /** @type {HTMLElement} */ (document.getElementById('palworld-route-tree'));
    const summary = /** @type {HTMLElement} */ (document.getElementById('palworld-route-summary'));
    const results = /** @type {HTMLElement} */ (document.querySelector('.palworld-results'));
    const exclusions = /** @type {HTMLElement} */ (document.querySelector('.palworld-exclusions'));
    const sourceList = /** @type {HTMLElement} */ (document.getElementById('palworld-sources'));
    const addSourceButton = /** @type {HTMLButtonElement} */ (document.getElementById('palworld-add-source'));
    const submitButton = /** @type {HTMLButtonElement} */ (document.getElementById('palworld-find-route'));
    const excludedList = /** @type {HTMLElement} */ (document.getElementById('palworld-excluded-list'));
    const addonsSummary = /** @type {HTMLElement} */ (document.getElementById('palworld-addons-summary'));
    const layout = /** @type {HTMLElement} */ (document.querySelector('.palworld-layout'));
    const setupViewButton = /** @type {HTMLButtonElement} */ (document.getElementById('palworld-view-setup'));
    const routeViewButton = /** @type {HTMLButtonElement} */ (document.getElementById('palworld-view-route'));
    const showRouteButton = /** @type {HTMLButtonElement} */ (document.getElementById('palworld-show-route'));
    const editSetupButton = /** @type {HTMLButtonElement} */ (document.getElementById('palworld-edit-setup'));
    const targetSummary = /** @type {HTMLElement} */ (document.getElementById('palworld-target-summary'));
    const targetError = /** @type {HTMLElement} */ (document.getElementById('palworld-target-error'));
    const ownedSummary = /** @type {HTMLElement} */ (document.getElementById('palworld-owned-summary'));
    const traitInputs = Array.from(/** @type {NodeListOf<HTMLSelectElement>} */ (document.querySelectorAll('.palworld-trait-fields select')));
    const mobileWorkspace = window.matchMedia('(max-width: 799px)');
    const sources = [];
    const excluded = new Set();
    const eggFormat = new Intl.NumberFormat(undefined, { maximumFractionDigits: 2 });
    let dataset;
    let manifest;
    let spriteImage;
    let targetPicker;
    let nextSourceId = 0;
    let routeGeneration = 0;
    let attempted = false;
    let hasSuccessfulRoute = false;
    let palSearchIndex = null;
    let treeResizeObserver = null;
    let workspaceView = 'setup';

    const PICKER_BATCH = 30;
    const DATA_PATH = '/assets/data/palworld/';
    const DATA_FILES = ['palcalc-db.json', 'palcalc-breeding.json', 'pal-thumbnails.json'];
    const CACHE_DB = 'wowiekowie-palworld';
    const CACHE_STORE = 'datasets';
    const CACHE_KEY = 'breeding-data';
    const CACHE_OPEN_TIMEOUT = 3000;
    const CACHE_READ_TIMEOUT = 6000;
    const CACHE_WRITE_TIMEOUT = 20000;

    /**
     * @template {keyof HTMLElementTagNameMap} K
     * @param {K} tag
     * @param {string} [className]
     * @param {string} [text]
     * @returns {HTMLElementTagNameMap[K]}
     */
    function element(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    /**
     * @param {string} text
     * @param {(event: MouseEvent) => void} handler
     * @param {string} [className]
     * @returns {HTMLButtonElement}
     */
    function button(text, handler, className) {
        const node = element('button', className, text);
        node.type = 'button';
        node.addEventListener('click', handler);
        return node;
    }

    function palFor(key) {
        return dataset.pals[dataset.indexByKey[key]];
    }

    function thumbnail(key) {
        const node = element('span', 'palworld-thumbnail');
        node.setAttribute('aria-hidden', 'true');
        const sprite = manifest.sprites[key];
        if (!sprite || !Number.isInteger(sprite.index) || sprite.index < 0 || sprite.index >= manifest.columns * manifest.rows) {
            node.classList.add('palworld-thumbnail-missing');
            node.textContent = '?';
            return node;
        }
        const scale = 48 / manifest.cell;
        const column = sprite.index % manifest.columns;
        const row = Math.floor(sprite.index / manifest.columns);
        node.style.backgroundImage = 'url(' + JSON.stringify(spriteImage) + ')';
        node.style.backgroundSize = (manifest.columns * manifest.cell * scale) + 'px ' + (manifest.rows * manifest.cell * scale) + 'px';
        node.style.backgroundPosition = (-column * manifest.cell * scale) + 'px ' + (-row * manifest.cell * scale) + 'px';
        return node;
    }

    function palIdentity(key) {
        const pal = palFor(key);
        const identity = element('span', 'palworld-pal-identity');
        identity.append(thumbnail(key), element('span', '', pal ? pal.name : key));
        return identity;
    }

    // "Info" destinations live on Palworld Database (palworld-db.com). Each per-Pal
    // page covers wild spawns, Alpha locations and special acquisition (raids, summons, eggs).
    // Its slug is the English display name lowercased with spaces as hyphens, variant words
    // kept (e.g. "Chillet Ignis" -> chillet-ignis). Names that do not reduce to a plain ASCII
    // slug, or unknown keys, link to the full Paldeck roster guide instead of a guessed page.
    const LOCATION_PAGE_BASE = 'https://www.palworld-db.com/pal/';
    const LOCATION_FALLBACK_URL = 'https://www.palworld-db.com/guides/list-of-all-pals-in-the-paldeck';

    function locationSlug(name) {
        if (typeof name !== 'string') return '';
        const slug = name.trim().toLowerCase().replace(/\s+/g, '-');
        return /^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(slug) ? slug : '';
    }

    // "Where to find" shows a spawn map hosted on this site. Its two JSON files are fetched
    // when a map first opens, once for every trigger, and stay out of DATA_FILES, the saved
    // browser copy and the data revision.
    const MAP_SOURCE_FILE = 'pal-map-source.json';
    const MAP_ZONES_FILE = 'pal-spawn-zones.json';
    const MAP_POPOVER_ID = 'palworld-map-popover';
    const MAP_OPEN_DELAY = 90;
    const MAP_CLOSE_DELAY = 160;
    const MAP_GAP = 8;
    // The popover sits on <body>, outside the page shell, so it takes these theme tokens with it.
    const MAP_THEME_TOKENS = ['--accent', '--ink', '--ink-soft', '--paper', '--panel-solid', '--space-xs', '--space-sm', '--step--1', '--step-0'];
    let mapDataPromise = null;
    let mapPopover = null;
    let mapObserver = null;
    let mapTrigger = null;
    let mapRequest = 0;
    let mapFailed = false;
    let mapOpenTimer = 0;
    let mapCloseTimer = 0;

    // Only same-origin /assets paths are ever requested (the site CSP is img-src 'self').
    function mapAssetPath(value) {
        return typeof value === 'string' && /^\/assets\/[A-Za-z0-9_.\/-]+$/.test(value) && !value.includes('..') ? value : '';
    }

    function mapAxis(axis) {
        if (!axis || (axis.axis !== 'x' && axis.axis !== 'y')) return null;
        if (typeof axis.scale !== 'number' || !isFinite(axis.scale)) return null;
        if (typeof axis.offset !== 'number' || !isFinite(axis.offset)) return null;
        return { axis: axis.axis, scale: axis.scale, offset: axis.offset };
    }

    // Keeps the usable maps and groups the raw zone list by pal key.
    function buildMapData(source, zones) {
        if (!source || !Array.isArray(source.maps) || !Array.isArray(zones)) throw new Error('The spawn map data has an unexpected shape.');
        // palLayerPrefix holds the prefix followed by a prose note ("pal_ — layerId is ..."),
        // so only its leading identifier is used.
        const spawnData = source.spawnData;
        const prefixMatch = /^[a-z0-9_]+/i.exec(spawnData && typeof spawnData.palLayerPrefix === 'string' ? spawnData.palLayerPrefix.trim() : '');
        const prefix = (prefixMatch ? prefixMatch[0] : 'pal_').toLowerCase();
        const maps = [];
        source.maps.forEach(function (map) {
            if (!map || typeof map.mapId !== 'string' || !map.projection) return;
            const image = mapAssetPath(map.image);
            const u = mapAxis(map.projection.u);
            const v = mapAxis(map.projection.v);
            if (!image || !u || !v) return;
            maps.push({
                mapId: map.mapId,
                label: typeof map.label === 'string' && map.label.trim() ? map.label.trim() : map.mapId,
                image: image,
                width: typeof map.width === 'number' && map.width > 0 ? map.width : 1,
                height: typeof map.height === 'number' && map.height > 0 ? map.height : 1,
                u: u,
                v: v
            });
        });
        if (!maps.length) throw new Error('The spawn map data lists no usable map.');
        const zonesByKey = new Map();
        zones.forEach(function (zone) {
            if (!zone || typeof zone.layerId !== 'string') return;
            const layer = zone.layerId.toLowerCase();
            if (!layer.startsWith(prefix)) return;
            const key = layer.slice(prefix.length);
            const list = zonesByKey.get(key);
            if (list) list.push(zone);
            else zonesByKey.set(key, [zone]);
        });
        return { maps: maps, zonesByKey: zonesByKey };
    }

    async function fetchMapJson(name) {
        const version = form.dataset.palworldMapVersion;
        const response = await fetch(DATA_PATH + name + (version ? '?v=' + encodeURIComponent(version) : ''));
        if (!response.ok) throw new Error('Could not load ' + name + ' (HTTP ' + response.status + ').');
        return response.json();
    }

    function loadMapData() {
        if (!mapDataPromise) {
            const pending = Promise.all([fetchMapJson(MAP_SOURCE_FILE), fetchMapJson(MAP_ZONES_FILE)]).then(function (files) {
                return buildMapData(files[0], files[1]);
            });
            mapDataPromise = pending;
            // A failed download is forgotten, so the next open tries again.
            pending.catch(function () {
                if (mapDataPromise === pending) mapDataPromise = null;
            });
        }
        return mapDataPromise;
    }

    function scheduleLocationMapClose() {
        window.clearTimeout(mapCloseTimer);
        mapCloseTimer = window.setTimeout(closeLocationMap, MAP_CLOSE_DELAY);
    }

    // One popover serves every trigger. It is fixed to the viewport on <body> because the
    // picker list and the tree stage clip their contents and the tree is drawn scaled.
    function locationMap() {
        if (mapPopover) return mapPopover;
        const root = element('div', 'palworld-map-popover');
        root.id = MAP_POPOVER_ID;
        root.hidden = true;
        root.setAttribute('role', 'group');
        root.setAttribute('aria-label', 'Spawn map');
        const title = element('p', 'palworld-map-popover-title');
        const status = element('p', 'palworld-map-popover-status');
        status.setAttribute('role', 'status');
        const figures = element('div', 'palworld-map-figures');
        root.append(title, status, figures);
        // Pressing the popover must not take focus from the trigger, or the map (and an open
        // picker list) would close under the pointer.
        root.addEventListener('mousedown', function (event) { event.preventDefault(); });
        root.addEventListener('mouseenter', function () { window.clearTimeout(mapCloseTimer); });
        root.addEventListener('mouseleave', scheduleLocationMapClose);
        document.addEventListener('keydown', function (event) {
            if (event.key !== 'Escape' || !mapTrigger) return;
            // Escape on the focused trigger closes only the map, not the picker list around it.
            if (document.activeElement === mapTrigger) event.stopPropagation();
            closeLocationMap();
        }, true);
        document.addEventListener('pointerdown', function (event) {
            const target = /** @type {Node | null} */ (event.target);
            if (mapTrigger && !mapTrigger.contains(target) && !root.contains(target)) closeLocationMap();
        }, true);
        document.addEventListener('scroll', placeLocationMap, true);
        window.addEventListener('resize', placeLocationMap);
        // Triggers are rebuilt with the picker list, the tree and the excluded list; a map
        // whose trigger has gone closes instead of pointing at nothing.
        mapObserver = new MutationObserver(function () {
            if (mapTrigger && !mapTrigger.isConnected) closeLocationMap();
        });
        document.body.append(root);
        mapPopover = { root: root, title: title, status: status, figures: figures };
        return mapPopover;
    }

    // Beside the trigger when there is room, otherwise below or above it, and always
    // clamped inside the viewport.
    function placeLocationMap() {
        if (!mapTrigger || !mapPopover || mapPopover.root.hidden) return;
        const root = mapPopover.root;
        const anchor = mapTrigger.getBoundingClientRect();
        const viewWidth = document.documentElement.clientWidth;
        const viewHeight = document.documentElement.clientHeight;
        const width = root.offsetWidth;
        const height = root.offsetHeight;
        let left;
        let top = anchor.top + anchor.height / 2 - height / 2;
        if (anchor.right + MAP_GAP + width <= viewWidth - MAP_GAP) {
            left = anchor.right + MAP_GAP;
        } else if (anchor.left - MAP_GAP - width >= MAP_GAP) {
            left = anchor.left - MAP_GAP - width;
        } else {
            left = anchor.left + anchor.width / 2 - width / 2;
            const fitsBelow = anchor.bottom + MAP_GAP + height <= viewHeight - MAP_GAP;
            const fitsAbove = anchor.top - MAP_GAP - height >= MAP_GAP;
            top = fitsBelow || !fitsAbove ? anchor.bottom + MAP_GAP : anchor.top - MAP_GAP - height;
        }
        left = Math.max(MAP_GAP, Math.min(left, viewWidth - MAP_GAP - width));
        top = Math.max(MAP_GAP, Math.min(top, viewHeight - MAP_GAP - height));
        root.style.left = Math.round(left) + 'px';
        root.style.top = Math.round(top) + 'px';
    }

    function showLocationMapMessage(text, isError) {
        const popover = locationMap();
        mapFailed = isError;
        popover.status.textContent = text;
        popover.status.classList.toggle('palworld-map-popover-error', isError);
        popover.figures.replaceChildren();
        popover.root.classList.remove('palworld-map-popover-wide');
    }

    // Draws one figure per map that has spawn zones for the pal: the map image with a dot
    // per zone, placed and sized as fractions of the image.
    function renderLocationMap(data, key, name) {
        const popover = locationMap();
        const zones = data.zonesByKey.get(String(key).toLowerCase()) || [];
        const figures = [];
        let total = 0;
        data.maps.forEach(function (map) {
            const stage = element('div', 'palworld-map-stage');
            const image = element('img');
            image.alt = '';
            image.decoding = 'async';
            stage.append(image);
            let spots = 0;
            zones.forEach(function (zone) {
                if (zone.mapId !== map.mapId) return;
                const left = map.u.scale * zone[map.u.axis] + map.u.offset;
                const top = map.v.scale * zone[map.v.axis] + map.v.offset;
                // Zones that fall off the image (or have no usable position) are skipped.
                if (!(left >= 0 && left <= 1 && top >= 0 && top <= 1)) return;
                const radius = typeof zone.radius === 'number' && isFinite(zone.radius) && zone.radius > 0 ? zone.radius * Math.abs(map.u.scale) : 0;
                const dot = element('span', 'palworld-map-dot');
                dot.style.left = (left * 100).toFixed(3) + '%';
                dot.style.top = (top * 100).toFixed(3) + '%';
                // Diameter as a share of the map width; the stylesheet sets the minimum visible size.
                dot.style.width = Math.min(100, radius * 200).toFixed(3) + '%';
                stage.append(dot);
                spots += 1;
            });
            // A map with no zones for this pal is left out, and its image is never requested.
            if (!spots) return;
            image.src = map.image;
            const spotsLabel = spots + (spots === 1 ? ' spawn spot' : ' spawn spots');
            stage.style.setProperty('aspect-ratio', map.width + ' / ' + map.height);
            stage.setAttribute('role', 'img');
            stage.setAttribute('aria-label', map.label + ' map with ' + spotsLabel + ' for ' + name);
            const caption = element('figcaption', '', map.label + ' · ' + spotsLabel);
            image.addEventListener('error', function () {
                caption.textContent = map.label + ' · ' + spotsLabel + ' (map image unavailable)';
            });
            const figure = element('figure', 'palworld-map-figure');
            figure.append(stage, caption);
            figures.push(figure);
            total += spots;
        });
        mapFailed = false;
        popover.status.classList.remove('palworld-map-popover-error');
        popover.status.textContent = total
            ? total + (total === 1 ? ' spawn spot' : ' spawn spots') + (figures.length > 1 ? ' across ' + figures.length + ' maps' : '')
            : 'No wild spawn locations recorded. Try Info for other ways to get this pal.';
        popover.root.classList.toggle('palworld-map-popover-wide', figures.length > 1);
        popover.figures.replaceChildren.apply(popover.figures, figures);
    }

    function openLocationMap(trigger, key, name) {
        window.clearTimeout(mapOpenTimer);
        window.clearTimeout(mapCloseTimer);
        if (!trigger || !trigger.isConnected) return;
        const popover = locationMap();
        // Already showing this pal: only a failed download is tried again.
        if (mapTrigger === trigger && !popover.root.hidden && !mapFailed) return;
        if (mapTrigger && mapTrigger !== trigger) mapTrigger.setAttribute('aria-expanded', 'false');
        mapTrigger = trigger;
        mapRequest += 1;
        const request = mapRequest;
        trigger.setAttribute('aria-controls', MAP_POPOVER_ID);
        trigger.setAttribute('aria-expanded', 'true');
        const theme = window.getComputedStyle(form);
        MAP_THEME_TOKENS.forEach(function (token) {
            const value = theme.getPropertyValue(token);
            if (value) popover.root.style.setProperty(token, value);
        });
        popover.title.textContent = name;
        showLocationMapMessage('Loading spawn map…', false);
        popover.root.hidden = false;
        mapObserver.observe(document.body, { childList: true, subtree: true });
        placeLocationMap();
        loadMapData().then(function (data) {
            if (request === mapRequest) renderLocationMap(data, key, name);
        }).catch(function () {
            // A missing or broken map never affects pal selection, routing or the tree.
            if (request === mapRequest) showLocationMapMessage('The spawn map could not be loaded. Open it again to retry.', true);
        }).then(function () {
            if (request === mapRequest) placeLocationMap();
        });
    }

    function closeLocationMap() {
        window.clearTimeout(mapOpenTimer);
        window.clearTimeout(mapCloseTimer);
        mapRequest += 1;
        mapFailed = false;
        if (mapTrigger) mapTrigger.setAttribute('aria-expanded', 'false');
        mapTrigger = null;
        if (!mapPopover || mapPopover.root.hidden) return;
        mapObserver.disconnect();
        mapPopover.root.hidden = true;
        mapPopover.figures.replaceChildren();
    }

    // Two controls per pal: "Where to find" opens the spawn map without navigating, and
    // "Info" is the external Palworld Database page.
    function locationLink(key) {
        const pal = palFor(key);
        const name = pal && typeof pal.name === 'string' && pal.name.trim() ? pal.name.trim() : String(key);
        const slug = pal ? locationSlug(pal.name) : '';
        const wrapper = element('span', 'palworld-location');
        const trigger = button('Where to find', function (event) {
            openLocationMap(event.currentTarget, key, name);
        }, 'palworld-location-link palworld-location-trigger');
        trigger.setAttribute('aria-label', 'Where to find ' + name + ' (shows the spawn map)');
        trigger.setAttribute('aria-expanded', 'false');
        trigger.addEventListener('mouseenter', function () {
            if (mapTrigger === trigger) window.clearTimeout(mapCloseTimer);
            window.clearTimeout(mapOpenTimer);
            mapOpenTimer = window.setTimeout(function () { openLocationMap(trigger, key, name); }, MAP_OPEN_DELAY);
        });
        trigger.addEventListener('mouseleave', function () {
            window.clearTimeout(mapOpenTimer);
            if (mapTrigger === trigger) scheduleLocationMapClose();
        });
        trigger.addEventListener('focus', function () { openLocationMap(trigger, key, name); });
        trigger.addEventListener('blur', function () {
            if (mapTrigger === trigger) closeLocationMap();
        });
        const info = element('a', 'palworld-location-link palworld-location-info' + (slug ? '' : ' palworld-location-fallback'), 'Info');
        info.href = slug ? LOCATION_PAGE_BASE + slug : LOCATION_FALLBACK_URL;
        info.target = '_blank';
        info.rel = 'noopener noreferrer';
        info.setAttribute('aria-label', slug
            ? 'Info on ' + name + ' (opens Palworld Database in a new tab)'
            : 'Info: look up ' + name + ' in the full Pal list (opens Palworld Database in a new tab)');
        wrapper.append(trigger, info);
        return wrapper;
    }

    function syncWorkspaceView() {
        layout.dataset.mobileView = workspaceView;
        setupViewButton.setAttribute('aria-selected', String(workspaceView === 'setup'));
        routeViewButton.setAttribute('aria-selected', String(workspaceView === 'route'));
        setupViewButton.tabIndex = workspaceView === 'setup' ? 0 : -1;
        routeViewButton.tabIndex = workspaceView === 'route' ? 0 : -1;
        if (!mobileWorkspace.matches) {
            form.removeAttribute('inert');
            form.removeAttribute('aria-hidden');
            results.removeAttribute('inert');
            results.removeAttribute('aria-hidden');
            return;
        }
        if (workspaceView === 'route' && !results.hidden) {
            form.setAttribute('inert', '');
            form.setAttribute('aria-hidden', 'true');
            results.removeAttribute('inert');
            results.removeAttribute('aria-hidden');
        } else {
            workspaceView = 'setup';
            layout.dataset.mobileView = workspaceView;
            setupViewButton.setAttribute('aria-selected', 'true');
            routeViewButton.setAttribute('aria-selected', 'false');
            setupViewButton.tabIndex = 0;
            routeViewButton.tabIndex = -1;
            form.removeAttribute('inert');
            form.removeAttribute('aria-hidden');
            results.setAttribute('inert', '');
            results.setAttribute('aria-hidden', 'true');
        }
    }

    function setWorkspaceView(view, focus) {
        if (view === 'route' && results.hidden) return;
        workspaceView = view;
        syncWorkspaceView();
        if (!focus) return;
        if (view === 'route') routeHeading.focus({ preventScroll: true });
        else if (targetPicker) targetPicker.input.focus({ preventScroll: true });
        else setupViewButton.focus();
    }

    function clearTargetError() {
        targetError.hidden = true;
        if (!targetPicker) return;
        targetPicker.input.removeAttribute('aria-invalid');
        targetPicker.input.setAttribute('aria-describedby', targetPicker.input.dataset.defaultDescription || '');
    }

    function showTargetError() {
        setWorkspaceView('setup', false);
        targetError.hidden = false;
        targetPicker.input.setAttribute('aria-invalid', 'true');
        targetPicker.input.setAttribute('aria-describedby', targetPicker.input.dataset.defaultDescription + ' ' + targetError.id);
        targetPicker.input.focus();
    }

    function desiredTraits() {
        const seen = new Set();
        return traitInputs.map(function (input) { return input.value.trim(); }).filter(function (trait) {
            if (!trait || seen.has(trait)) return false;
            seen.add(trait);
            return true;
        });
    }

    function syncTraitSelectOptions(changedInput) {
        const changedTrait = changedInput && changedInput.value.trim();
        if (changedTrait && traitInputs.some(function (input) {
            return input !== changedInput && input.value.trim() === changedTrait;
        })) {
            changedInput.value = '';
        }
        const selected = new Set(desiredTraits());
        traitInputs.forEach(function (input) {
            Array.from(input.options).forEach(function (option) {
                option.disabled = Boolean(option.value && option.value !== input.value && selected.has(option.value));
            });
        });
    }

    function updateSetupSummaries() {
        const traitCount = desiredTraits().length;
        targetSummary.textContent = targetPicker && targetPicker.key ? targetPicker.input.value : 'Not selected';
        addonsSummary.textContent = traitCount ? traitCount + (traitCount === 1 ? ' passive' : ' passives') : 'None selected';
        ownedSummary.textContent = sources.length + (sources.length === 1 ? ' row' : ' rows');
    }

    function clearRoute() {
        tree.replaceChildren();
        tree.scrollLeft = 0;
        tree.scrollTop = 0;
        summary.replaceChildren();
        summary.hidden = true;
    }

    function fitRoute() {
        const stage = /** @type {HTMLElement | null} */ (tree.firstElementChild);
        const root = stage && /** @type {HTMLElement | null} */ (stage.firstElementChild);
        if (!stage || !root) return;
        const styles = window.getComputedStyle(tree);
        const innerWidth = tree.clientWidth - parseFloat(styles.paddingLeft) - parseFloat(styles.paddingRight);
        const naturalWidth = root.scrollWidth;
        const naturalHeight = root.scrollHeight;
        if (innerWidth <= 0 || naturalWidth <= 0 || naturalHeight <= 0) return;
        const scale = Math.min(1, Math.max(0.6, innerWidth / naturalWidth));
        root.style.setProperty('--palworld-tree-scale', String(scale));
        stage.style.setProperty('width', (naturalWidth * scale) + 'px');
        stage.style.setProperty('height', (naturalHeight * scale) + 'px');
    }

    function updateAddonsSummary() {
        updateSetupSummaries();
    }

    function setSubmitMode(update) {
        submitButton.removeAttribute('data-busy');
        submitButton.textContent = update ? 'Update route' : 'Find route';
    }

    function revealResults(focusOutcome) {
        results.hidden = false;
        routeViewButton.disabled = false;
        routeViewButton.setAttribute('aria-disabled', 'false');
        showRouteButton.disabled = false;
        setWorkspaceView('route', focusOutcome !== false);
        if (!focusOutcome || mobileWorkspace.matches || typeof results.scrollIntoView !== 'function') return;
        const reduceMotion = typeof window.matchMedia === 'function'
            && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        results.scrollIntoView({ behavior: reduceMotion ? 'auto' : 'smooth', block: 'nearest' });
    }

    function markRouteStale() {
        results.dataset.routeState = 'stale';
        routeHeading.textContent = 'Breeding route result — update needed';
        tree.setAttribute('inert', '');
        tree.setAttribute('aria-disabled', 'true');
        exclusions.hidden = true;
        routeStatus.textContent = 'Route out of date. Update it to use your current setup.';
        setSubmitMode(true);
    }

    function invalidate() {
        updateAddonsSummary();
        routeGeneration += 1;
        results.setAttribute('aria-busy', 'false');
        submitButton.disabled = false;
        if (!attempted) return;
        if (hasSuccessfulRoute) {
            markRouteStale();
            return;
        }
        attempted = false;
        clearRoute();
        results.hidden = true;
        results.dataset.routeState = 'empty';
        routeStatus.textContent = '';
        setSubmitMode(false);
    }

    // Search text for every pal, built once on first use. It holds strings only;
    // choice elements are created per batch while a picker is open.
    function palSearch() {
        if (!palSearchIndex) {
            palSearchIndex = dataset.pals.map(function (pal) {
                return { pal: pal, search: (pal.name + ' ' + pal.internalName + ' ' + (pal.paldexNo === null ? '' : pal.paldexNo)).toLowerCase() };
            });
        }
        return palSearchIndex;
    }

    // Native buttons keep the searchable picker usable with Tab and Enter.
    // Arrow keys also move between matches without requiring a custom combobox.
    // Matches are rendered in batches of PICKER_BATCH as the list is scrolled or
    // navigated, and removed again when the list closes.
    function createPicker(host, id, labelText) {
        const wrapper = element('div', 'palworld-picker');
        const label = element('label', '', labelText);
        label.htmlFor = id;
        const input = element('input');
        input.type = 'search';
        input.id = id;
        input.autocomplete = 'off';
        input.placeholder = 'Search by name or Paldeck number';
        input.setAttribute('aria-controls', id + '-matches');
        input.setAttribute('aria-expanded', 'false');
        const hint = element('p', 'palworld-help', 'Type to filter, then choose a pal. Use Tab or Arrow Down to reach matches.');
        hint.id = id + '-help';
        input.dataset.defaultDescription = hint.id;
        input.setAttribute('aria-describedby', hint.id);
        const count = element('p', 'palworld-picker-count');
        count.setAttribute('role', 'status');
        const matches = element('ul', 'palworld-picker-matches');
        matches.id = id + '-matches';
        matches.setAttribute('aria-label', labelText + ' matches');
        matches.hidden = true;
        const selected = element('div', 'palworld-picker-selected');
        const picker = { key: '', input: input, label: label, matches: matches };
        const moreItem = element('li', 'palworld-picker-more');
        let found = [];
        let choices = [];
        let generation = 0;

        function placeMatches() {
            if (matches.hidden) return;
            const rect = input.getBoundingClientRect();
            const edge = 8;
            const gap = 6;
            const below = window.innerHeight - rect.bottom - gap - edge;
            const above = rect.top - gap - edge;
            const openAbove = below < 180 && above > below;
            const maxHeight = Math.max(120, Math.min(288, openAbove ? above : below));
            const width = Math.min(Math.max(260, rect.width), window.innerWidth - (edge * 2));
            const left = Math.max(edge, Math.min(rect.left, window.innerWidth - width - edge));
            matches.style.left = left + 'px';
            matches.style.width = width + 'px';
            matches.style.maxHeight = maxHeight + 'px';
            matches.style.top = (openAbove ? Math.max(edge, rect.top - gap - maxHeight) : rect.bottom + gap) + 'px';
        }

        function close() {
            generation += 1;
            matches.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            matches.replaceChildren();
            found = [];
            choices = [];
        }

        function choose(pal) {
            picker.key = pal.key;
            input.value = pal.name;
            if (id === 'palworld-target') clearTargetError();
            selected.replaceChildren(palIdentity(pal.key), locationLink(pal.key));
            input.focus();
            close();
            count.textContent = pal.name + ' selected.';
            invalidate();
        }

        // Appends the next batch of matches. The "show more" row stays last until
        // every match is rendered, so nothing is cut off without a way to reach it.
        function renderBatch() {
            const start = choices.length;
            const end = Math.min(start + PICKER_BATCH, found.length);
            if (end === start) return;
            const moreFocused = document.activeElement === moreButton;
            const fragment = document.createDocumentFragment();
            found.slice(start, end).forEach(function (entry) {
                const pal = entry.pal;
                const item = element('li', 'palworld-picker-row');
                const choice = button('', function () { choose(pal); });
                choice.append(palIdentity(pal.key));
                if (pal.paldexNo !== null) choice.append(element('span', 'palworld-pal-number', '#' + pal.paldexNo));
                // The location controls sit beside the selection button, never inside it.
                item.append(choice, locationLink(pal.key));
                fragment.append(item);
                choices.push(choice);
            });
            matches.insertBefore(fragment, moreItem.parentNode === matches ? moreItem : null);
            const remaining = found.length - end;
            if (remaining) {
                moreButton.textContent = 'Show more pals (' + remaining + ' not shown yet)';
                if (moreItem.parentNode !== matches) matches.append(moreItem);
            }
            // Keep keyboard focus inside the list when the row it was on moves on or goes away.
            if (moreFocused) choices[start].focus();
            if (!remaining) moreItem.remove();
        }

        // Renders the rest one batch per task, then moves focus to the last match.
        function renderRemaining(token) {
            renderBatch();
            if (choices.length < found.length) {
                window.setTimeout(function () {
                    if (token === generation) renderRemaining(token);
                }, 0);
            } else if (choices.length && matches.contains(document.activeElement)) {
                choices[choices.length - 1].focus();
            }
        }

        const moreButton = button('', function () {
            const start = choices.length;
            renderBatch();
            if (choices[start]) choices[start].focus();
        });
        moreItem.append(moreButton);

        function filter() {
            const query = input.value.trim().toLowerCase();
            generation += 1;
            found = palSearch().filter(function (entry) { return entry.search.includes(query); });
            choices = [];
            matches.replaceChildren();
            matches.scrollTop = 0;
            matches.hidden = false;
            input.setAttribute('aria-expanded', 'true');
            placeMatches();
            renderBatch();
            if (!found.length) count.textContent = 'No matching pals. Try another name.';
            else count.textContent = found.length + ' matching pals.' + (choices.length < found.length ? ' More load as you scroll or arrow down.' : '');
        }

        input.addEventListener('focus', filter);
        input.addEventListener('input', function () {
            picker.key = '';
            if (id === 'palworld-target') clearTargetError();
            selected.replaceChildren();
            filter();
        });
        input.addEventListener('keydown', function (event) {
            if (event.key === 'ArrowDown' || (event.key === 'Enter' && !matches.hidden)) {
                event.preventDefault();
                filter();
                if (choices.length) choices[0].focus();
            } else if (event.key === 'Escape') {
                event.preventDefault();
                close();
            }
        });
        matches.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                event.preventDefault();
                input.focus();
                close();
                return;
            }
            if (!['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) return;
            event.preventDefault();
            if (event.key === 'End') {
                renderRemaining(generation);
                return;
            }
            const onMore = document.activeElement === moreButton;
            let current = choices.indexOf(/** @type {HTMLButtonElement} */ (document.activeElement));
            // Focus on a row's "Where to find" trigger or Info link counts as being on that row's match.
            if (current < 0 && document.activeElement) {
                const row = document.activeElement.closest('.palworld-picker-row');
                if (row) current = choices.indexOf(/** @type {HTMLButtonElement} */ (row.firstElementChild));
            }
            let next = 0;
            if (event.key === 'ArrowUp') next = onMore ? choices.length - 1 : current - 1;
            else if (event.key === 'ArrowDown') next = onMore ? choices.length : current + 1;
            // Stepping past the last rendered match pulls in the next batch first.
            if (next >= choices.length) renderBatch();
            if (choices.length) choices[Math.max(0, Math.min(next, choices.length - 1))].focus();
        });
        matches.addEventListener('scroll', function () {
            if (matches.hidden || choices.length >= found.length) return;
            if (matches.scrollTop + matches.clientHeight >= matches.scrollHeight - 96) renderBatch();
        });
        wrapper.addEventListener('focusout', function (event) {
            if (!wrapper.contains(/** @type {Node | null} */ (event.relatedTarget))) close();
        });
        window.addEventListener('resize', placeMatches);
        window.addEventListener('scroll', placeMatches, true);
        wrapper.append(label, input, hint, count, matches, selected);
        host.append(wrapper);
        return picker;
    }

    function refreshSourceTraits(source) {
        source.traitChoices.replaceChildren();
        const traits = desiredTraits();
        const wanted = new Set(traits);
        source.selectedTraits.forEach(function (trait) {
            if (!wanted.has(trait)) source.selectedTraits.delete(trait);
        });
        traits.forEach(function (trait) {
            const label = element('label', 'palworld-checkbox');
            const checkbox = element('input');
            checkbox.type = 'checkbox';
            checkbox.checked = source.selectedTraits.has(trait);
            checkbox.addEventListener('change', function () {
                if (checkbox.checked) source.selectedTraits.add(trait);
                else source.selectedTraits.delete(trait);
                invalidate();
            });
            label.append(checkbox, element('span', '', trait));
            source.traitChoices.append(label);
        });
        if (!traits.length) source.traitChoices.append(element('p', 'palworld-help', 'Choose desired passives in step 2 to add checkboxes here.'));
    }

    function updateSourceLabels() {
        sources.forEach(function (source, index) {
            const number = index + 1;
            source.legend.textContent = 'Owned Pal ' + number;
            source.picker.label.textContent = 'Species for owned Pal ' + number;
            source.picker.matches.setAttribute('aria-label', 'Species for owned Pal ' + number + ' matches');
            source.remove.textContent = 'Remove owned Pal ' + number;
            source.remove.setAttribute('aria-label', 'Remove owned Pal ' + number);
        });
        updateSetupSummaries();
    }

    function addSource(focus) {
        const id = 'palworld-source-' + (++nextSourceId);
        const row = element('fieldset', 'palworld-source');
        const legend = element('legend');
        row.append(legend);
        const picker = createPicker(row, id + '-species', 'Owned Pal species');
        const traits = element('fieldset', 'palworld-source-traits');
        traits.append(element('legend', '', 'Desired passives carried'));
        const traitChoices = element('div', 'palworld-trait-choices');
        traits.append(traitChoices);
        const source = { id: id, row: row, legend: legend, picker: picker, traitChoices: traitChoices, selectedTraits: new Set(), remove: null };
        const remove = button('Remove owned Pal', function () {
            const index = sources.indexOf(source);
            sources.splice(index, 1);
            row.remove();
            updateSourceLabels();
            invalidate();
            const next = sources[index] || sources[index - 1];
            if (next) next.picker.input.focus();
            else addSourceButton.focus();
        }, 'palworld-remove');
        source.remove = remove;
        row.append(traits, remove);
        sources.push(source);
        sourceList.append(row);
        updateSourceLabels();
        refreshSourceTraits(source);
        invalidate();
        if (focus) picker.input.focus();
    }

    function renderExcluded() {
        excludedList.replaceChildren();
        document.getElementById('palworld-excluded-empty').hidden = excluded.size > 0;
        excluded.forEach(function (key) {
            const item = element('li');
            const name = palFor(key).name;
            const restore = button('Restore ' + name, function () {
                excluded.delete(key);
                renderExcluded();
                runRoute(false);
                routeStatus.focus();
            });
            item.append(palIdentity(key), locationLink(key), restore);
            excludedList.append(item);
        });
    }

    // Each branch is an <li> holding the pal's card followed by an ordered list of
    // its two parents, so the accessible hierarchy matches the drawn tree.
    function renderNode(node, isTarget, showEmptyTraitChip) {
        const item = element('li', 'palworld-tree-branch');
        const card = element('article', 'palworld-node palworld-node-' + node.type + (isTarget ? ' palworld-node-target' : ''));
        const typeLabel = node.type === 'breed' ? 'Breed' : node.type === 'source' ? 'Owned pal' : 'Helper pal';
        card.append(element('p', 'palworld-node-type', isTarget ? 'Target · ' + typeLabel : typeLabel));
        const heading = element('h4', 'palworld-node-heading');
        heading.append(palIdentity(node.pal));
        card.append(heading, locationLink(node.pal));
        const chips = element('ul', 'palworld-chips');
        chips.setAttribute('aria-label', 'Wanted traits carried');
        const traits = node.type === 'helper' ? [] : node.traits;
        traits.forEach(function (trait) { chips.append(element('li', 'palworld-chip', trait)); });
        if (!traits.length && showEmptyTraitChip) chips.append(element('li', 'palworld-chip palworld-chip-empty', 'No wanted traits'));
        card.append(chips);
        if (node.type === 'breed') {
            card.append(element('p', 'palworld-eggs', eggFormat.format(node.expectedEggs) + ' expected eggs'));
        } else if (node.type === 'helper') {
            const excludeButton = button("Don't have", function () {
                excluded.add(node.pal);
                renderExcluded();
                runRoute(false);
                routeStatus.focus();
            });
            excludeButton.setAttribute('aria-label', "Don't have " + palFor(node.pal).name + ' as a helper');
            card.append(excludeButton);
        }
        item.append(card);
        if (node.type === 'breed') {
            const parents = element('ol', 'palworld-parents');
            parents.setAttribute('aria-label', 'Parents bred together for ' + palFor(node.pal).name);
            node.parents.forEach(function (parent) { parents.append(renderNode(parent, false, showEmptyTraitChip)); });
            item.append(parents);
        }
        return item;
    }

    function runRoute(focusOutcome) {
        if (!dataset) return;
        if (!targetPicker.key) {
            showTargetError();
            return;
        }
        clearTargetError();
        attempted = true;
        const generation = ++routeGeneration;
        const wantedTraits = desiredTraits();
        const request = {
            target: targetPicker.key,
            traits: wantedTraits,
            sources: sources.filter(function (source) {
                return source.picker.key;
            }).map(function (source) {
                return {
                    id: source.id,
                    pal: source.picker.key,
                    traits: wantedTraits.filter(function (trait) { return source.selectedTraits.has(trait); })
                };
            }),
            excluded: Array.from(excluded)
        };
        const updating = hasSuccessfulRoute;
        if (!updating) clearRoute();
        results.dataset.routeState = 'computing';
        routeHeading.textContent = updating ? 'Updating breeding route' : 'Breeding route result';
        tree.setAttribute('inert', '');
        tree.setAttribute('aria-disabled', 'true');
        exclusions.hidden = true;
        routeStatus.textContent = updating ? 'Updating the breeding route…' : 'Finding a breeding route…';
        results.setAttribute('aria-busy', 'true');
        submitButton.dataset.busy = 'true';
        submitButton.textContent = updating ? 'Updating route…' : 'Finding route…';
        submitButton.disabled = true;
        revealResults(focusOutcome !== false);
        // Give the busy state a chance to paint before the synchronous engine runs.
        window.requestAnimationFrame(function () {
            window.setTimeout(function () {
                if (generation !== routeGeneration) return;
                try {
                    const result = (/** @type {typeof globalThis & { PalworldBreeding: PalworldBreedingUiEngine }} */ (globalThis)).PalworldBreeding.findRoute(dataset, request);
                    if (!result.ok) {
                        if (updating) {
                            markRouteStale();
                        } else {
                            clearRoute();
                            hasSuccessfulRoute = false;
                            results.dataset.routeState = 'outcome';
                            routeHeading.textContent = 'Breeding route result';
                            setSubmitMode(false);
                        }
                        routeStatus.textContent = result.message;
                        return;
                    }
                    const stage = element('div', 'palworld-tree-stage');
                    const root = element('ol', 'palworld-tree');
                    root.setAttribute('aria-label', 'Breeding route: the target first, then each pal followed by the two parents bred together to make it');
                    root.append(renderNode(result.root, true, wantedTraits.length > 0));
                    stage.append(root);
                    const summaryItems = [
                        element('span', '', eggFormat.format(result.totalEggs) + ' total expected eggs'),
                        element('span', '', result.stepCount + (result.stepCount === 1 ? ' breeding step' : ' breeding steps'))
                    ];
                    clearRoute();
                    tree.append(stage);
                    summary.append(...summaryItems);
                    summary.hidden = false;
                    hasSuccessfulRoute = true;
                    results.dataset.routeState = 'current';
                    routeHeading.textContent = 'Breeding route result';
                    tree.removeAttribute('inert');
                    tree.removeAttribute('aria-disabled');
                    exclusions.hidden = false;
                    renderExcluded();
                    setSubmitMode(false);
                    fitRoute();
                    routeStatus.textContent = 'Breeding route ready.';
                } catch (error) {
                    if (updating) {
                        markRouteStale();
                    } else {
                        clearRoute();
                        hasSuccessfulRoute = false;
                        results.dataset.routeState = 'outcome';
                        routeHeading.textContent = 'Breeding route result';
                        setSubmitMode(false);
                    }
                    routeStatus.textContent = 'Unable to find a route: ' + (error instanceof Error ? error.message : 'Please try again.');
                } finally {
                    if (generation !== routeGeneration) return;
                    results.setAttribute('aria-busy', 'false');
                    submitButton.disabled = false;
                }
            }, 0);
        });
    }

    // Passive traits in Pal Calc's db.json carry a numeric "Rank" tier (-3..-1 detrimental,
    // 1-3 positive, 4 = top tier / 4-bar). The db also holds Rank-4 entries that are not real
    // in-game passives (untranslated "en Text" placeholders, internal effects, accessory skills
    // such as "Defense Up Lv. 4"); those have IsStandardPassiveSkill false. So the wanted-trait
    // dropdowns list only entries whose Rank is the number 4 AND whose IsStandardPassiveSkill is
    // strictly true (inheritance flags are deliberately ignored: Legend and Lucky are not randomly
    // inheritable but are real 4-bar passives). English name per entry, de-duplicated and
    // sorted case-insensitively. Entries with a missing or non-numeric Rank, or a missing or
    // non-boolean IsStandardPassiveSkill, are excluded.
    const TOP_PASSIVE_RANK = 4;

    function isTopTierPassive(entry) {
        return typeof entry.Rank === 'number' && entry.Rank === TOP_PASSIVE_RANK
            && entry.IsStandardPassiveSkill === true;
    }

    function passiveTraitNames(db) {
        const raw = db && db.PassiveSkills;
        const entries = Array.isArray(raw) ? raw : (raw && typeof raw === 'object' ? Object.values(raw) : []);
        const names = new Set();
        entries.forEach(function (entry) {
            if (!entry || typeof entry !== 'object') return;
            if (!isTopTierPassive(entry)) return;
            const localized = entry.LocalizedNames && typeof entry.LocalizedNames === 'object' ? entry.LocalizedNames.en : undefined;
            const name = typeof localized === 'string' && localized.trim() ? localized : entry.Name;
            if (typeof name === 'string' && name.trim()) names.add(name.trim());
        });
        return Array.from(names).sort(function (a, b) {
            return a.localeCompare(b, undefined, { sensitivity: 'base' });
        });
    }

    function populateTraitSelects(names) {
        traitInputs.forEach(function (select) {
            const blank = element('option', '', 'No trait');
            blank.value = '';
            const options = names.map(function (name) {
                const option = element('option', '', name);
                option.value = name;
                return option;
            });
            select.replaceChildren(blank, ...options);
            select.value = '';
        });
        syncTraitSelectOptions();
    }

    // Lets a status message paint before synchronous parsing; the timer covers background tabs.
    /** @returns {Promise<void>} */
    function yieldToPaint() {
        return new Promise(function (resolve) {
            let done = false;
            function finish() {
                if (done) return;
                done = true;
                resolve();
            }
            window.requestAnimationFrame(function () { window.setTimeout(finish, 0); });
            window.setTimeout(finish, 120);
        });
    }

    // The server-derived revision covers all three JSON inputs. Without usable
    // metadata the planner still works, it just downloads on every visit.
    function cacheConfig() {
        const revision = form.dataset.palworldRevision || '';
        const format = form.dataset.palworldCacheFormat || '';
        if (!/^[a-f0-9]{16,64}$/.test(revision) || !/^[1-9][0-9]{0,5}$/.test(format)) return null;
        return { revision: revision, format: Number(format) };
    }

    // Every cache step is bounded: a missing, blocked, hung or failing store
    // rejects so the caller can fall back to the network.
    function openCache() {
        return new Promise(function (resolve, reject) {
            let done = false;
            let timer = 0;
            function fail(error) {
                if (done) return;
                done = true;
                window.clearTimeout(timer);
                reject(error);
            }
            timer = window.setTimeout(function () { fail(new Error('Opening the saved data timed out.')); }, CACHE_OPEN_TIMEOUT);
            let request;
            try {
                const factory = window.indexedDB;
                if (!factory) {
                    fail(new Error('Browser storage is unavailable.'));
                    return;
                }
                request = factory.open(CACHE_DB, 1);
            } catch (error) {
                fail(error);
                return;
            }
            request.onupgradeneeded = function () {
                const db = request.result;
                if (!db.objectStoreNames.contains(CACHE_STORE)) db.createObjectStore(CACHE_STORE);
            };
            request.onblocked = function () { fail(new Error('Browser storage is blocked.')); };
            request.onerror = function (event) {
                if (event && typeof event.preventDefault === 'function') event.preventDefault();
                fail(request.error || new Error('Browser storage could not be opened.'));
            };
            request.onsuccess = function () {
                const db = request.result;
                if (done) {
                    // Opened after we gave up: release it so it cannot block later opens.
                    db.close();
                    return;
                }
                done = true;
                window.clearTimeout(timer);
                db.onversionchange = function () { db.close(); };
                resolve(db);
            };
        });
    }

    // Runs one transaction and resolves with the kept value only after it commits.
    function cacheTransaction(mode, timeout, work) {
        return openCache().then(function (db) {
            return new Promise(function (resolve, reject) {
                let done = false;
                let result;
                let transaction = null;
                let timer = 0;
                function finish(error) {
                    if (done) return;
                    done = true;
                    window.clearTimeout(timer);
                    try { db.close(); } catch (closeError) { /* already closed */ }
                    if (error) reject(error);
                    else resolve(result);
                }
                timer = window.setTimeout(function () {
                    try { if (transaction) transaction.abort(); } catch (abortError) { /* already finished */ }
                    finish(new Error('Browser storage timed out.'));
                }, timeout);
                try {
                    transaction = db.transaction(CACHE_STORE, mode);
                    transaction.oncomplete = function () { finish(null); };
                    transaction.onabort = function () { finish(transaction.error || new Error('Browser storage aborted the request.')); };
                    transaction.onerror = function () { finish(transaction.error || new Error('Browser storage failed.')); };
                    work(transaction.objectStore(CACHE_STORE), function (value) { result = value; });
                } catch (error) {
                    finish(error);
                }
            });
        });
    }

    function clearCache() {
        cacheTransaction('readwrite', CACHE_WRITE_TIMEOUT, function (store) { store.clear(); }).catch(function () {});
    }

    // Resolves with the three raw JSON texts for this revision, or null. Never rejects.
    function readCache(cache) {
        return cacheTransaction('readonly', CACHE_READ_TIMEOUT, function (store, keep) {
            const request = store.get(CACHE_KEY);
            request.onsuccess = function () { keep(request.result); };
        }).then(function (record) {
            if (record === undefined || record === null) return null;
            if (typeof record !== 'object' || record.format !== cache.format || record.revision !== cache.revision ||
                typeof record.db !== 'string' || typeof record.breeding !== 'string' || typeof record.thumbnails !== 'string') {
                // Another revision or an unreadable shape: remove it rather than keep stale data around.
                clearCache();
                return null;
            }
            return [record.db, record.breeding, record.thumbnails];
        }).catch(function () { return null; });
    }

    // One record in one transaction, so a revision is either stored whole or not at all.
    function writeCache(cache, texts) {
        return cacheTransaction('readwrite', CACHE_WRITE_TIMEOUT, function (store) {
            store.clear();
            store.put({
                format: cache.format,
                revision: cache.revision,
                savedAt: Date.now(),
                db: texts[0],
                breeding: texts[1],
                thumbnails: texts[2]
            }, CACHE_KEY);
        });
    }

    function downloadSize() {
        const bytes = Number(form.dataset.palworldDataBytes);
        return Number.isFinite(bytes) && bytes > 0 ? 'about ' + (bytes / 1000000).toFixed(1) + ' MB' : 'several MB';
    }

    function dataUrl(name, revision) {
        return DATA_PATH + name + (revision ? '?v=' + encodeURIComponent(revision) : '');
    }

    async function fetchText(name, revision) {
        const response = await fetch(dataUrl(name, revision));
        if (!response.ok) throw new Error('Could not load ' + name + ' (HTTP ' + response.status + ').');
        return response.text();
    }

    // Bytes that crossed the network for the three bulk requests. Resource Timing gives
    // what the browser actually transferred (headers plus compressed body, 0 when its own
    // HTTP cache answered). Where an entry is missing, the uncompressed payload size stands
    // in as an upper bound and the result is labelled as an estimate.
    function measureTransfer(revision, texts) {
        let bytes = 0;
        let measured = true;
        DATA_FILES.forEach(function (name, index) {
            let size = null;
            try {
                const url = new URL(dataUrl(name, revision), window.location.href).href;
                const entries = performance.getEntriesByName(url, 'resource');
                const entry = /** @type {PerformanceResourceTiming | undefined} */ (entries[entries.length - 1]);
                if (entry && Number.isFinite(entry.transferSize)) size = entry.transferSize;
            } catch (error) {
                size = null;
            }
            if (size === null) {
                measured = false;
                size = new Blob([texts[index]]).size;
            }
            bytes += size;
        });
        return { bytes: bytes, measure: measured ? 'resource-timing' : 'payload-size-estimate' };
    }

    function download(revision) {
        const size = downloadSize();
        let received = 0;
        let active = true;
        function report() {
            if (!active) return;
            loadStatus.textContent = 'Downloading breeding data (' + size + '): ' + received + ' of ' + DATA_FILES.length + ' files received…';
        }
        report();
        return Promise.all(DATA_FILES.map(function (name) {
            return fetchText(name, revision).then(function (text) {
                received += 1;
                report();
                return text;
            });
        })).then(function (texts) {
            active = false;
            return texts;
        }, function (error) {
            active = false;
            throw error;
        });
    }

    function parsePayloads(texts) {
        return texts.map(function (text, index) {
            try {
                return JSON.parse(text);
            } catch (error) {
                throw new Error(DATA_FILES[index] + ' is not valid JSON.');
            }
        });
    }

    // Validates the three payloads and builds the dataset without touching page state,
    // so unusable cached data can be discarded before anything is shown.
    function prepare(engine, data) {
        const sprites = data[2];
        if (!sprites || !sprites.sprites || typeof sprites.sprites !== 'object' ||
            typeof sprites.image !== 'string' || !sprites.image.startsWith('/') ||
            !Number.isInteger(sprites.cell) || sprites.cell <= 0 ||
            !Number.isInteger(sprites.columns) || sprites.columns <= 0 ||
            !Number.isInteger(sprites.rows) || sprites.rows <= 0) {
            throw new Error('The thumbnail manifest is unusable.');
        }
        const imageUrl = new URL(sprites.image, window.location.origin);
        if (imageUrl.origin !== window.location.origin) throw new Error('Thumbnails must be hosted on this site.');
        const traitNames = passiveTraitNames(data[0]);
        if (!traitNames.length) throw new Error('The breeding data lists no passive traits.');
        return {
            manifest: sprites,
            spriteImage: imageUrl.href,
            traitNames: traitNames,
            dataset: engine.buildDataset(data[0], data[1])
        };
    }

    async function load() {
        try {
            const engine = (/** @type {typeof globalThis & { PalworldBreeding: PalworldBreedingUiEngine }} */ (globalThis)).PalworldBreeding;
            if (!engine) throw new Error('The breeding engine did not load.');
            const cache = cacheConfig();
            let ready = null;
            let downloaded = null;
            if (cache) {
                loadStatus.textContent = 'Checking this browser for saved breeding data…';
                const saved = await readCache(cache);
                if (saved) {
                    loadStatus.textContent = 'Loading breeding data saved in this browser…';
                    await yieldToPaint();
                    try {
                        ready = prepare(engine, parsePayloads(saved));
                    } catch (error) {
                        // Corrupt or incompatible saved data: drop it and download a fresh set.
                        ready = null;
                        clearCache();
                    }
                }
            }
            if (!ready) {
                downloaded = await download(cache ? cache.revision : '');
                loadStatus.textContent = 'Download complete. Preparing the planner…';
                await yieldToPaint();
                ready = prepare(engine, parsePayloads(downloaded));
            }
            manifest = ready.manifest;
            spriteImage = ready.spriteImage;
            dataset = ready.dataset;
            populateTraitSelects(ready.traitNames);
            document.getElementById('palworld-data-version').textContent = dataset.version;
            targetPicker = createPicker(document.getElementById('palworld-target-picker'), 'palworld-target', 'Search target pal');
            addSource(false);
            controls.disabled = false;
            // Startup measurements: where the data came from, when controls became usable, and
            // how many bytes the three bulk requests transferred (0 when no request was made).
            form.dataset.palworldLoadSource = downloaded ? 'network' : 'cache';
            form.dataset.palworldReadyMs = String(Math.round(performance.now()));
            const transfer = downloaded
                ? measureTransfer(cache ? cache.revision : '', downloaded)
                : { bytes: 0, measure: 'no-request' };
            form.dataset.palworldTransferredBytes = String(transfer.bytes);
            form.dataset.palworldTransferMeasure = transfer.measure;
            const readyText = 'Planner ready.';
            loadStatus.textContent = readyText;
            if (!downloaded || !cache) return;
            // Only a fully downloaded and validated set is saved, and only after the controls are usable.
            window.setTimeout(function () {
                writeCache(cache, downloaded).catch(function () {
                    // Caching is optional; the ready planner does not need another status announcement.
                });
            }, 0);
        } catch (error) {
            controls.disabled = true;
            loadStatus.classList.add('palworld-error');
            loadStatus.textContent = 'Unable to load the planner: ' + (error instanceof Error ? error.message : 'An unexpected error occurred.') + ' Reload this page to try again.';
            document.getElementById('palworld-data-version').textContent = 'unavailable';
        }
    }

    routeStatus.tabIndex = -1;
    tree.tabIndex = 0;
    tree.setAttribute('role', 'region');
    tree.setAttribute('aria-label', 'Breeding tree; wide routes shrink to fit when possible and scroll sideways when needed');
    if ('ResizeObserver' in globalThis) {
        treeResizeObserver = new ResizeObserver(fitRoute);
        treeResizeObserver.observe(tree);
    } else {
        window.addEventListener('resize', fitRoute);
    }
    form.addEventListener('submit', function (event) {
        event.preventDefault();
        runRoute(true);
    });
    setupViewButton.addEventListener('click', function () { setWorkspaceView('setup', true); });
    routeViewButton.addEventListener('click', function () { setWorkspaceView('route', true); });
    showRouteButton.addEventListener('click', function () { setWorkspaceView('route', true); });
    editSetupButton.addEventListener('click', function () { setWorkspaceView('setup', true); });
    [setupViewButton, routeViewButton].forEach(function (viewButton, index, buttons) {
        viewButton.addEventListener('keydown', function (event) {
            if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
            event.preventDefault();
            let nextIndex = index;
            if (event.key === 'Home') nextIndex = 0;
            else if (event.key === 'End') nextIndex = buttons.length - 1;
            else nextIndex = (index + (event.key === 'ArrowRight' ? 1 : buttons.length - 1)) % buttons.length;
            const next = buttons[nextIndex];
            if (next.disabled) return;
            setWorkspaceView(next === routeViewButton ? 'route' : 'setup', false);
            next.focus();
        });
    });
    mobileWorkspace.addEventListener('change', syncWorkspaceView);
    syncWorkspaceView();
    form.addEventListener('input', invalidate);
    traitInputs.forEach(function (input) {
        input.addEventListener('change', function () {
            syncTraitSelectOptions(input);
            sources.forEach(refreshSourceTraits);
            updateAddonsSummary();
        });
    });
    addSourceButton.addEventListener('click', function () { addSource(true); });
    load();
}());
