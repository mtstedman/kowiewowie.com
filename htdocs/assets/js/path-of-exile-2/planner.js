// Production caches static JavaScript for seven days and the page versions
// only this file, so every dependency carries the first 12 hex digits of its
// own SHA-256. tests/poe2-tree.test.mjs fails when a token is stale and prints
// the expected one. TypeScript cannot resolve a query-string specifier, so the
// namespaces are cast to the unversioned modules' types below.
// @ts-ignore
import * as treeData from './tree-data.js?v=2dec32b83a6c';
// @ts-ignore
import * as optimizer from './optimizer.js?v=d39fbf3013a7';
// @ts-ignore
import * as buildsApi from './builds-api.js?v=14de1306bb90';
// @ts-ignore
import * as buildCode from './build-code.js?v=8e57f78d8ca4';
// @ts-ignore
import * as buildFile from './build-file.js?v=753b81c000af';
// @ts-ignore
import * as inventoryModule from './inventory.js?v=710599b204ac';
// @ts-ignore
import * as treeArt from './tree-art.js?v=7ad1be4bc152';

const { loadTree, buildAllocationModel, summarizeRouteBonuses } = /** @type {typeof import('./tree-data.js')} */ (treeData);
const { findMinimalRoute, findConnection } = /** @type {typeof import('./optimizer.js')} */ (optimizer);
const { listBuilds, createBuild, updateBuild, deleteBuild } = /** @type {typeof import('./builds-api.js')} */ (buildsApi);
const { TREE_ART } = /** @type {typeof import('./tree-art.js')} */ (treeArt);
const { encodeBuildCode, decodeBuildCode, extractBuildCode } = /** @type {typeof import('./build-code.js')} */ (buildCode);
const { BuildFileError, formatBuildFile, serializeBuildFile, buildFileName } = /** @type {typeof import('./build-file.js')} */ (buildFile);
const { InventoryError, normalizeInventory, calculateInventoryStats } = /** @type {typeof import('./inventory.js')} */ (inventoryModule);

const SVG_NS = 'http://www.w3.org/2000/svg';
const MIN_SCALE = 0.01;
const MAX_SCALE = 2.5;
// Below this zoom the game's framed icons are a few pixels wide, so nodes are
// drawn as plain dots; from it on they use the official sprite sheets.
const ART_MIN_SCALE = 0.12;
// World units per sprite-sheet pixel: the sheets are exported at half scale.
const ART_UNITS = 1 / TREE_ART.scale;
// Frame families by node kind; each has unallocated/can-allocate/allocated art.
const FRAME_STATES = {
  PSSkillFrame: ['PSSkillFrame', 'PSSkillFrameHighlighted', 'PSSkillFrameActive'],
  NotableFrame: ['NotableFrameUnallocated', 'NotableFrameCanAllocate', 'NotableFrameAllocated'],
  KeystoneFrame: ['KeystoneFrameUnallocated', 'KeystoneFrameCanAllocate', 'KeystoneFrameAllocated'],
  JewelFrame: ['JewelFrameUnallocated', 'JewelFrameCanAllocate', 'JewelFrameAllocated'],
  AscendancyFrameNormal: ['AscendancyFrameNormalUnallocated', 'AscendancyFrameNormalCanAllocate', 'AscendancyFrameNormalAllocated'],
  AscendancyFrameNotable: ['AscendancyFrameNotableUnallocated', 'AscendancyFrameNotableCanAllocate', 'AscendancyFrameNotableAllocated'],
  AscendancyStartNode: ['AscendancyStartNode', 'AscendancyStartNode', 'AscendancyStartNode'],
};

// Ordinary passive-point budget behind the character-level estimate. The
// pinned GGG export (1.0.0) describes tree topology only and carries no reward
// accounting, so these figures follow the 0.5-era community wiki
// (poe2wiki.net: Passive_skill_tree, Quest_rewards): one passive point per
// level gained (none at level 1, level cap 100) plus twelve 2-point campaign
// rewards across Acts 1-4 and the Interludes. Weapon-set capacity reuses those
// 24 points rather than adding a pool. League/endgame rewards and
// ascendancy-granted extra passives are deliberately not counted. This is a
// display estimate only; nothing here limits allocation.
const CAMPAIGN_PASSIVE_POINTS = 24;
const MAX_CHARACTER_LEVEL = 100;
const STANDARD_PASSIVE_BUDGET = MAX_CHARACTER_LEVEL - 1 + CAMPAIGN_PASSIVE_POINTS;

const KIND_LABELS = {
  classStart: 'Class start',
  ascendancyStart: 'Ascendancy start',
  keystone: 'Keystone',
  notable: 'Notable',
  jewelSocket: 'Jewel socket',
  small: 'Passive',
};

const INVENTORY_SLOTS = [
  ['main_hand', 'Main hand'],
  ['off_hand', 'Off hand'],
  ['helmet', 'Helmet'],
  ['body_armour', 'Body armour'],
  ['gloves', 'Gloves'],
  ['boots', 'Boots'],
  ['belt', 'Belt'],
  ['amulet', 'Amulet'],
  ['ring_1', 'Ring 1'],
  ['ring_2', 'Ring 2'],
];

const INVENTORY_METRICS = {
  Defense: [
    ['armour', 'Armour'],
    ['evasion', 'Evasion'],
    ['energy_shield', 'Energy Shield'],
  ],
  Offense: [
    ['physical_min', 'Physical damage minimum'],
    ['physical_max', 'Physical damage maximum'],
    ['attacks_per_second', 'Attacks per second'],
    ['physical_dps', 'Physical DPS'],
  ],
};

// Gap between the pointer (or focused node) and the tooltip, in CSS pixels.
const TOOLTIP_OFFSET = 16;

const elements = {
  status: /** @type {HTMLParagraphElement} */ (document.querySelector('#poe2-status')),
  classSelect: /** @type {HTMLSelectElement} */ (document.querySelector('#poe2-class')),
  ascendancySelect: /** @type {HTMLSelectElement} */ (document.querySelector('#poe2-ascendancy')),
  buildControls: /** @type {HTMLFieldSetElement} */ (document.querySelector('#poe2-build-controls')),
  searchForm: /** @type {HTMLFormElement} */ (document.querySelector('#poe2-search')),
  searchInput: /** @type {HTMLInputElement} */ (document.querySelector('#poe2-node-query')),
  searchButton: /** @type {HTMLButtonElement} */ (document.querySelector('#poe2-search button')),
  passiveTotal: /** @type {HTMLElement} */ (document.querySelector('#poe2-passive-total')),
  ascendancyTotal: /** @type {HTMLElement} */ (document.querySelector('#poe2-ascendancy-total')),
  levelEstimate: /** @type {HTMLElement} */ (document.querySelector('#poe2-level-estimate')),
  levelEstimateNote: /** @type {HTMLElement} */ (document.querySelector('#poe2-level-estimate-note')),
  fitButton: /** @type {HTMLButtonElement} */ (document.querySelector('#poe2-fit')),
  resetButton: /** @type {HTMLButtonElement} */ (document.querySelector('#poe2-reset')),
  retryButton: /** @type {HTMLButtonElement} */ (document.querySelector('#poe2-retry')),
  zoomOut: /** @type {HTMLButtonElement} */ (document.querySelector('#poe2-zoom-out')),
  zoomIn: /** @type {HTMLButtonElement} */ (document.querySelector('#poe2-zoom-in')),
  treePanel: /** @type {HTMLElement} */ (document.querySelector('.poe2-tree-panel')),
  tree: /** @type {SVGSVGElement} */ (document.querySelector('#poe2-tree')),
  viewport: /** @type {SVGGElement} */ (document.querySelector('#poe2-viewport')),
  artDefs: /** @type {SVGDefsElement} */ (document.querySelector('#poe2-art-defs')),
  backdrop: /** @type {SVGGElement} */ (document.querySelector('#poe2-backdrop')),
  edgeLayer: /** @type {SVGGElement} */ (document.querySelector('#poe2-edges')),
  nodeLayer: /** @type {SVGGElement} */ (document.querySelector('#poe2-nodes')),
  detailsTitle: /** @type {HTMLHeadingElement} */ (document.querySelector('#poe2-details-title')),
  nodeMeta: /** @type {HTMLParagraphElement} */ (document.querySelector('#poe2-node-meta')),
  nodeStats: /** @type {HTMLUListElement} */ (document.querySelector('#poe2-node-stats')),
  toggleNode: /** @type {HTMLButtonElement} */ (document.querySelector('#poe2-toggle-node')),
  toggleMustHave: /** @type {HTMLButtonElement} */ (document.querySelector('#poe2-toggle-must-have')),
  toggleConsidered: /** @type {HTMLButtonElement} */ (document.querySelector('#poe2-toggle-considered')),
  compactTitle: /** @type {HTMLHeadingElement} */ (document.querySelector('#poe2-compact-title')),
  compactToggleNode: /** @type {HTMLButtonElement} */ (document.querySelector('#poe2-compact-toggle-node')),
  compactToggleMustHave: /** @type {HTMLButtonElement} */ (document.querySelector('#poe2-compact-toggle-must-have')),
  compactToggleConsidered: /** @type {HTMLButtonElement} */ (document.querySelector('#poe2-compact-toggle-considered')),
  consideredDetails: /** @type {HTMLDetailsElement} */ (document.querySelector('#poe2-considered-details')),
  consideredCount: /** @type {HTMLElement} */ (document.querySelector('#poe2-considered-count')),
  consideredList: /** @type {HTMLUListElement} */ (document.querySelector('#poe2-considered-list')),
  clearConsidered: /** @type {HTMLButtonElement} */ (document.querySelector('#poe2-clear-considered')),
  copyLink: /** @type {HTMLButtonElement} */ (document.querySelector('#poe2-copy-link')),
  copyCode: /** @type {HTMLButtonElement} */ (document.querySelector('#poe2-copy-code')),
  exportBuildFile: /** @type {HTMLButtonElement} */ (document.querySelector('#poe2-export-build-file')),
  importCode: /** @type {HTMLTextAreaElement} */ (document.querySelector('#poe2-import-code')),
  importBuild: /** @type {HTMLButtonElement} */ (document.querySelector('#poe2-import-build')),
  shareStatus: /** @type {HTMLParagraphElement} */ (document.querySelector('#poe2-share-status')),
  mustHaveEmpty: /** @type {HTMLParagraphElement} */ (document.querySelector('#poe2-must-have-empty')),
  mustHaveList: /** @type {HTMLUListElement} */ (document.querySelector('#poe2-must-have-list')),
  mustHaveDetails: /** @type {HTMLDetailsElement} */ (document.querySelector('#poe2-must-have-details')),
  mustHaveCount: /** @type {HTMLElement} */ (document.querySelector('#poe2-must-have-count')),
  findRoute: /** @type {HTMLButtonElement} */ (document.querySelector('#poe2-find-route')),
  routeControls: /** @type {HTMLElement} */ (document.querySelector('.poe2-must-haves')),
  routeStatus: /** @type {HTMLParagraphElement} */ (document.querySelector('#poe2-route-status')),
  clearMustHaves: /** @type {HTMLButtonElement} */ (document.querySelector('#poe2-clear-must-haves')),
  clearRoute: /** @type {HTMLButtonElement} */ (document.querySelector('#poe2-clear-route')),
  routeSummary: /** @type {HTMLDivElement} */ (document.querySelector('#poe2-route-summary')),
  bonusSummary: /** @type {HTMLDivElement} */ (document.querySelector('#poe2-bonus-summary')),
  inventoryStatus: /** @type {HTMLParagraphElement} */ (document.querySelector('#poe2-inventory-status')),
  inventorySlots: /** @type {HTMLDivElement} */ (document.querySelector('#poe2-inventory-slots')),
  inventoryComparison: /** @type {HTMLDivElement} */ (document.querySelector('#poe2-inventory-comparison')),
  inventorySources: /** @type {HTMLDivElement} */ (document.querySelector('#poe2-inventory-sources')),
  savedBuildForm: /** @type {HTMLFormElement} */ (document.querySelector('#poe2-saved-build-form')),
  characterName: /** @type {HTMLInputElement} */ (document.querySelector('#poe2-character-name')),
  buildName: /** @type {HTMLInputElement} */ (document.querySelector('#poe2-build-name')),
  saveBuild: /** @type {HTMLButtonElement} */ (document.querySelector('#poe2-save-build')),
  saveBuildAsNew: /** @type {HTMLButtonElement} */ (document.querySelector('#poe2-save-build-as-new')),
  savedBuildOwner: /** @type {HTMLParagraphElement} */ (document.querySelector('#poe2-saved-build-owner')),
  savedBuildStatus: /** @type {HTMLParagraphElement} */ (document.querySelector('#poe2-saved-build-status')),
  savedBuildEmpty: /** @type {HTMLParagraphElement} */ (document.querySelector('#poe2-saved-build-empty')),
  savedBuildList: /** @type {HTMLUListElement} */ (document.querySelector('#poe2-saved-build-list')),
  version: /** @type {HTMLSpanElement} */ (document.querySelector('#poe2-version')),
  tooltip: /** @type {HTMLDivElement} */ (document.querySelector('#poe2-tooltip')),
};

const state = {
  data: null,
  model: null,
  nodeById: new Map(),
  nodeElements: new Map(),
  edgeElements: [],
  allocated: new Set(),
  inventory: normalizeInventory(undefined),
  // Node IDs that are a legal next allocation for `allocated` under `model`;
  // null means it must be recomputed (see currentAvailability).
  available: null,
  rootIds: new Set(),
  // Node IDs the user requires in the computed route, in marking order.
  mustHaves: new Set(),
  // Node IDs kept for later: shown on the tree and saved with builds, never
  // routed. A node is a must-have or considered, not both.
  considered: new Set(),
  // Summary of the last computed route: { nodeCount, passive, ascendancy, exact, stale } or null.
  // `exact` is false when the route is not proven shortest.
  route: null,
  computing: false,
  enabled: false,
  selectedId: null,
  classId: null,
  ascendancyId: null,
  savedBuilds: [],
  savedBuildOwner: null,
  loadedBuildId: null,
  buildsBusy: false,
  view: { x: 0, y: 0, scale: 1 },
  bounds: null,
  fitScale: MIN_SCALE,
  viewFitted: false,
  viewSize: null,
  renderedScale: null,
  drag: null,
  // Node whose tooltip is showing, or null.
  tooltipNodeId: null,
};

// The game's background tile; its versioned URL lives in the art manifest.
elements.tree.style.setProperty('--poe2-tile', `url("${TREE_ART.images.background.url}")`);

function setStatus(message, error = false) {
  elements.status.textContent = message;
  elements.status.classList.toggle('poe2-notice--error', error);
}

function setRouteStatus(message, error = false) {
  elements.routeStatus.textContent = message;
  elements.routeStatus.classList.toggle('is-error', error);
}

function setEnabled(enabled) {
  state.enabled = enabled;
  elements.buildControls.disabled = !enabled;
  elements.searchInput.disabled = !enabled;
  elements.searchButton.disabled = !enabled;
  elements.fitButton.disabled = !enabled;
  elements.resetButton.disabled = !enabled;
  elements.zoomIn.disabled = !enabled;
  elements.zoomOut.disabled = !enabled;
  if (!enabled) {
    elements.toggleMustHave.disabled = true;
    elements.toggleConsidered.disabled = true;
  }
  renderMustHaves();
  syncSavedBuildControls();
}

function nodeName(nodeId) {
  return state.nodeById.get(nodeId)?.name || `Node ${nodeId}`;
}

function plural(count, singular, pluralForm = `${singular}s`) {
  return `${count.toLocaleString()} ${count === 1 ? singular : pluralForm}`;
}

// Export stat text marks glossary terms as [Term] or [Term|shown words];
// display the words a player reads in game.
function readableStat(text) {
  return text.replace(/\[([^\]|]*)\|([^\]]*)\]/g, '$2').replace(/\[([^\]|]*)\]/g, '$1');
}

/** @param {readonly string[]} stats */
function readableStatLines(stats) {
  return stats.flatMap((stat) => readableStat(stat).split(/\r?\n/)).filter((line) => line.trim() !== '');
}

function nodeKindLabel(node) {
  const label = KIND_LABELS[node.kind] || 'Passive';
  return node.domain === 'ascendancy' && node.kind !== 'ascendancyStart' ? `Ascendancy ${label.toLowerCase()}` : label;
}

/**
 * Show the character level implied by `passive` paid passive points when every
 * ordinary campaign reward is assumed collected, or an unavailable state when
 * there is no model to cost against.
 *
 * @param {number | null} passive Paid passive cost from the model (no ascendancy, no free roots).
 * @param {string} [unavailableNote] Explanation shown when `passive` is null.
 */
function renderLevelEstimate(passive, unavailableNote = 'Level estimate unavailable.') {
  if (passive === null) {
    elements.levelEstimate.textContent = '—';
    elements.levelEstimateNote.textContent = unavailableNote;
    return;
  }
  if (passive > STANDARD_PASSIVE_BUDGET) {
    const excess = passive - STANDARD_PASSIVE_BUDGET;
    elements.levelEstimate.textContent = `Over level ${MAX_CHARACTER_LEVEL}`;
    elements.levelEstimateNote.textContent = `${passive} passive points is ${excess} more than the standard level-${MAX_CHARACTER_LEVEL} budget of ${STANDARD_PASSIVE_BUDGET} (${MAX_CHARACTER_LEVEL - 1} from levels + up to ${CAMPAIGN_PASSIVE_POINTS} campaign-granted).`;
    return;
  }
  const level = Math.max(1, passive - CAMPAIGN_PASSIVE_POINTS + 1);
  elements.levelEstimate.textContent = `Level ${level}`;
  if (passive === 0) {
    elements.levelEstimateNote.textContent = 'Estimated level. No passive points spent yet.';
  } else if (passive <= CAMPAIGN_PASSIVE_POINTS) {
    elements.levelEstimateNote.textContent = `Estimated minimum level. ${plural(passive, 'point')} fit within the up to ${CAMPAIGN_PASSIVE_POINTS} campaign-granted passive points, which are earned during the campaign, not at level 1.`;
  } else {
    elements.levelEstimateNote.textContent = `Estimated level + up to ${CAMPAIGN_PASSIVE_POINTS} campaign-granted passive points (assumes all are collected).`;
  }
}

function plannerUsable() {
  return state.enabled && Boolean(state.model) && !state.computing;
}

// The API's message is general ("some fields are invalid"); its details name
// the field and the rule, so show them too.
function savedBuildErrorText(error, fallback) {
  if (!(error instanceof Error)) return fallback;
  const details = /** @type {{ details?: unknown }} */ (error).details;
  const reasons = details && typeof details === 'object'
    ? Object.values(details).filter((reason) => typeof reason === 'string')
    : [];
  return [error.message, ...reasons].join(' ');
}

function setSavedBuildStatus(message, error = false) {
  elements.savedBuildStatus.textContent = message;
  elements.savedBuildStatus.classList.toggle('is-error', error);
}

function syncSavedBuildControls() {
  const unavailable = !plannerUsable() || state.buildsBusy;
  elements.saveBuild.disabled = unavailable;
  elements.saveBuildAsNew.hidden = !state.loadedBuildId;
  elements.saveBuildAsNew.disabled = unavailable;
  elements.copyLink.disabled = unavailable;
  elements.copyCode.disabled = unavailable;
  elements.exportBuildFile.disabled = unavailable;
  elements.importBuild.disabled = unavailable;
  for (const button of elements.savedBuildList.querySelectorAll('button')) {
    button.disabled = state.buildsBusy || (button.dataset.buildAction === 'load' && !plannerUsable());
  }
}

function updateSavedBuildOwner() {
  elements.savedBuildOwner.textContent = state.savedBuildOwner === 'user'
    ? 'Builds are saved to your signed-in account.'
    : state.savedBuildOwner === 'guest'
      ? 'Builds are saved to this browser with a guest cookie.'
      : 'Saved-build ownership is unavailable.';
}

function savedBuildClassLabel(build) {
  const classOption = state.data?.classes.find((option) => option.id === build.class_id);
  const className = classOption?.name || build.class_id;
  if (!build.ascendancy_id) return `${className} · No ascendancy`;
  const ascendancy = classOption?.ascendancies.find((option) => option.id === build.ascendancy_id);
  return `${className} · ${ascendancy?.name || build.ascendancy_id}`;
}

function savedBuildTime(value) {
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? value : date.toLocaleString();
}

function renderSavedBuilds() {
  elements.savedBuildList.replaceChildren();
  for (const build of state.savedBuilds) {
    const item = document.createElement('li');

    const title = document.createElement('div');
    title.className = 'poe2-saved-build-title';
    title.textContent = `${build.character_name} — ${build.build_name}`;

    const meta = document.createElement('div');
    meta.className = 'poe2-saved-build-meta';
    meta.textContent = `${savedBuildClassLabel(build)} · Updated ${savedBuildTime(build.updated_at)}`;

    const actions = document.createElement('div');
    actions.className = 'poe2-saved-build-buttons';

    const loadButton = document.createElement('button');
    loadButton.type = 'button';
    loadButton.dataset.buildAction = 'load';
    loadButton.textContent = 'Load';
    loadButton.setAttribute('aria-label', `Load ${build.build_name} for ${build.character_name}`);
    loadButton.addEventListener('click', () => loadSavedBuild(build));

    const deleteButton = document.createElement('button');
    deleteButton.type = 'button';
    deleteButton.dataset.buildAction = 'delete';
    deleteButton.className = 'poe2-saved-build-delete';
    deleteButton.textContent = 'Delete';
    deleteButton.setAttribute('aria-label', `Delete ${build.build_name} for ${build.character_name}`);
    deleteButton.addEventListener('click', () => removeSavedBuild(build));

    actions.append(loadButton, deleteButton);
    item.append(title, meta, actions);
    elements.savedBuildList.append(item);
  }

  const empty = state.savedBuilds.length === 0;
  elements.savedBuildEmpty.hidden = !empty;
  elements.savedBuildList.hidden = empty;
  syncSavedBuildControls();
}

function setBuildsBusy(busy) {
  state.buildsBusy = busy;
  elements.savedBuildForm.setAttribute('aria-busy', String(busy));
  syncSavedBuildControls();
}

function readBuildNames() {
  const characterName = elements.characterName.value.trim();
  const buildName = elements.buildName.value.trim();
  if (characterName.length === 0 || characterName.length > 64) {
    setSavedBuildStatus('Character name must be between 1 and 64 characters.', true);
    elements.characterName.focus();
    return null;
  }
  if (buildName.length === 0 || buildName.length > 80) {
    setSavedBuildStatus('Build name must be between 1 and 80 characters.', true);
    elements.buildName.focus();
    return null;
  }
  return { characterName, buildName };
}

function currentBuildSnapshot(names) {
  return {
    character_name: names.characterName,
    build_name: names.buildName,
    class_id: state.classId,
    ascendancy_id: state.ascendancyId,
    tree_version: state.data.version,
    allocated_node_ids: [...state.allocated],
    must_have_node_ids: [...state.mustHaves],
    considered_node_ids: [...state.considered],
    inventory: normalizeInventory(state.inventory),
  };
}

function storeSavedBuild(build) {
  state.savedBuilds = [build, ...state.savedBuilds.filter((candidate) => candidate.id !== build.id)]
    .sort((left, right) => new Date(right.updated_at).getTime() - new Date(left.updated_at).getTime());
  state.savedBuildOwner = build.owner;
  state.loadedBuildId = build.id;
  updateSavedBuildOwner();
  scheduleDraftSave();
  renderSavedBuilds();
}

async function saveCurrentBuild(asNew = false) {
  const names = readBuildNames();
  if (!names) return;
  if (!plannerUsable() || state.buildsBusy) {
    setSavedBuildStatus('Wait until the planner is ready before saving.', true);
    return;
  }

  setBuildsBusy(true);
  setSavedBuildStatus(asNew || !state.loadedBuildId ? 'Saving a new build…' : 'Updating the loaded build…');
  try {
    const input = currentBuildSnapshot(names);
    const build = !asNew && state.loadedBuildId
      ? await updateBuild(state.loadedBuildId, input)
      : await createBuild(input);
    storeSavedBuild(build);
    setSavedBuildStatus(`${build.build_name} saved for ${build.character_name}.`);
  } catch (error) {
    setSavedBuildStatus(savedBuildErrorText(error, 'The build could not be saved.'), true);
  } finally {
    setBuildsBusy(false);
  }
}

async function refreshSavedBuilds() {
  setBuildsBusy(true);
  setSavedBuildStatus('Loading saved builds…');
  try {
    const result = await listBuilds();
    state.savedBuilds = result.builds;
    state.savedBuildOwner = result.owner;
    if (state.loadedBuildId && !state.savedBuilds.some((build) => build.id === state.loadedBuildId)) {
      state.loadedBuildId = null;
    }
    updateSavedBuildOwner();
    renderSavedBuilds();
    if (result.adoptedFromGuest > 0 || result.guestBuildsRemaining > 0) {
      const moved = `${plural(result.adoptedFromGuest, 'build')} saved in this browser before you signed in ${result.adoptedFromGuest === 1 ? 'was' : 'were'} added to your account.`;
      const left = result.guestBuildsRemaining > 0
        ? ` ${plural(result.guestBuildsRemaining, 'build')} did not fit within the 100-build limit and ${result.guestBuildsRemaining === 1 ? 'stays' : 'stay'} in this browser.`
        : '';
      setSavedBuildStatus(`${moved}${left}`);
    } else {
      setSavedBuildStatus(state.savedBuilds.length === 0 ? '' : `${plural(state.savedBuilds.length, 'saved build')} loaded.`);
    }
  } catch (error) {
    state.savedBuildOwner = null;
    updateSavedBuildOwner();
    setSavedBuildStatus(savedBuildErrorText(error, 'Saved builds are unavailable.'), true);
  } finally {
    setBuildsBusy(false);
  }
}

function loadSavedBuild(build) {
  applyBuild(build, { report: setSavedBuildStatus, origin: 'saved', savedId: build.id });
}

function buildVersionNote(build, origin) {
  return !build.tree_version || build.tree_version === state.data.version
    ? ''
    : ` ${origin === 'saved' ? 'Saved' : origin === 'unsaved' ? 'Earlier' : 'Shared'} export ${build.tree_version} differs from loaded export ${state.data.version}.`;
}

// Puts a build into the planner: one of the visitor's saved builds, or one
// decoded from a share code (which has no saved id, so saving it makes a new
// build). Returns whether it loaded.
function applyBuild(build, { report, origin, savedId }) {
  if (state.buildsBusy) {
    report(`The planner is busy with saved builds. Try loading the ${origin} build again when it finishes.`, true);
    return false;
  }
  if (!plannerUsable()) {
    report(`Wait until the planner is ready before loading the ${origin} build.`, true);
    return false;
  }

  const versionNote = buildVersionNote(build, origin);
  let inventory;
  try {
    inventory = normalizeInventory(build.inventory);
  } catch (error) {
    report(`${error instanceof Error ? error.message : `The ${origin} inventory is invalid.`}${versionNote}`, true);
    return false;
  }
  const classOption = state.data.classes.find((option) => option.id === build.class_id);
  if (!classOption) {
    report(`The ${origin} class ${build.class_id} is not available in this tree export.${versionNote}`, true);
    return false;
  }
  if (build.ascendancy_id && !classOption.ascendancies.some((option) => option.id === build.ascendancy_id)) {
    report(`The ${origin} ascendancy ${build.ascendancy_id} is not available for ${classOption.name}.${versionNote}`, true);
    return false;
  }

  let nextModel;
  try {
    nextModel = buildAllocationModel(state.data, build.class_id, build.ascendancy_id || null);
  } catch (error) {
    report(`${savedBuildErrorText(error, `The ${origin} build could not be loaded with this tree export.`)}${versionNote}`, true);
    return false;
  }
  const validation = nextModel.validateAllocation(build.allocated_node_ids);
  if (!validation.valid) {
    report(`${validation.reason || `The ${origin} allocation is not valid for this tree export.`}${versionNote}`, true);
    return false;
  }

  setBuildsBusy(true);
  try {
    elements.classSelect.value = build.class_id;
    populateAscendancies(build.ascendancy_id || '');
    rebuildModel(build.class_id, build.ascendancy_id, false, nextModel);
    state.loadedBuildId = null;
    syncSavedBuildControls();

    state.inventory = inventory;
    renderInventoryManager();
    setAllocation(new Set(build.allocated_node_ids));
    const modelNodeIds = new Set(state.model.nodes.map((node) => node.id));
    state.mustHaves = new Set(build.must_have_node_ids.filter((nodeId) => modelNodeIds.has(nodeId)));
    state.considered = new Set((build.considered_node_ids || [])
      .filter((nodeId) => modelNodeIds.has(nodeId) && !state.mustHaves.has(nodeId)));
    state.route = null;
    renderRouteSummary();
    updateGraphState();
    renderMustHaves();
    elements.characterName.value = build.character_name;
    elements.buildName.value = build.build_name;
    state.loadedBuildId = savedId;
    syncSavedBuildControls();

    if (origin === 'saved') {
      report(`${build.build_name} loaded for ${build.character_name}.${versionNote}`);
    } else if (origin === 'unsaved') {
      report(`Picked up where you left off: ${plural(build.allocated_node_ids.length, 'allocated passive')}, ${plural(state.mustHaves.size, 'must-have')}.${versionNote}`);
    } else {
      const named = build.build_name ? `${build.build_name}${build.character_name ? ` for ${build.character_name}` : ''}` : 'Shared build';
      report(`${named} imported: ${plural(build.allocated_node_ids.length, 'allocated passive')}. Save it to keep a copy.${versionNote}`);
    }
    // Queued after buildGraph's own fit-and-focus, so the view frames the build.
    requestAnimationFrame(() => fitTree());
    return true;
  } catch (error) {
    report(savedBuildErrorText(error, `The ${origin} build could not be loaded.`), true);
    return false;
  } finally {
    setBuildsBusy(false);
  }
}

// The build being worked on is kept in this browser, so a reload or a later
// visit picks up where the visitor left off without saving a named build.
const DRAFT_KEY = 'poe2-planner-draft-v1';
let draftReady = false;
let draftTimer = 0;

function writeDraft() {
  window.clearTimeout(draftTimer);
  draftTimer = 0;
  if (!draftReady || !state.model || !state.data) return;
  try {
    window.localStorage.setItem(DRAFT_KEY, JSON.stringify({ ...currentSharedBuild(), loaded_build_id: state.loadedBuildId }));
  } catch {
    // Storage is unavailable or full: the planner works without a draft.
  }
}

// Coalesces the several updates one action makes into a single write.
function scheduleDraftSave() {
  if (!draftReady || draftTimer) return;
  draftTimer = window.setTimeout(writeDraft, 200);
}

function readDraft() {
  let draft;
  try {
    draft = JSON.parse(window.localStorage.getItem(DRAFT_KEY) || 'null');
  } catch {
    return null;
  }
  const idList = (value) => Array.isArray(value) && value.every((id) => typeof id === 'string');
  if (!draft || typeof draft !== 'object' || typeof draft.class_id !== 'string'
    || !idList(draft.allocated_node_ids) || !idList(draft.must_have_node_ids) || !idList(draft.considered_node_ids)) return null;
  return {
    ...draft,
    ascendancy_id: typeof draft.ascendancy_id === 'string' ? draft.ascendancy_id : null,
    character_name: typeof draft.character_name === 'string' ? draft.character_name : '',
    build_name: typeof draft.build_name === 'string' ? draft.build_name : '',
    loaded_build_id: typeof draft.loaded_build_id === 'string' ? draft.loaded_build_id : null,
  };
}

// Returns whether a stored draft was put back into the planner.
function restoreDraft() {
  const draft = readDraft();
  if (!draft) return false;
  return applyBuild(draft, { report: setStatus, origin: 'unsaved', savedId: draft.loaded_build_id });
}

function setShareStatus(message, error = false) {
  elements.shareStatus.textContent = message;
  elements.shareStatus.classList.toggle('is-error', error);
}

// The planner's current build, in the shape share codes carry.
function currentSharedBuild() {
  return {
    class_id: state.classId,
    ascendancy_id: state.ascendancyId,
    tree_version: state.data.version,
    allocated_node_ids: [...state.allocated],
    must_have_node_ids: [...state.mustHaves],
    considered_node_ids: [...state.considered],
    character_name: elements.characterName.value.trim(),
    build_name: elements.buildName.value.trim(),
    inventory: normalizeInventory(state.inventory),
  };
}

/** @param {'link' | 'code'} kind */
async function copyShare(kind) {
  if (!plannerUsable()) return;
  const code = await encodeBuildCode(currentSharedBuild());
  const text = kind === 'link' ? `${window.location.origin}${window.location.pathname}#build=${code}` : code;
  try {
    await navigator.clipboard.writeText(text);
    setShareStatus(kind === 'link' ? 'Share link copied.' : 'Build code copied.');
  } catch {
    // No clipboard access (an insecure context or a denied permission): leave
    // the text selected so the visitor can copy it themselves.
    elements.importCode.value = text;
    elements.importCode.select();
    setShareStatus(`Copy the selected ${kind === 'link' ? 'link' : 'code'} to share it.`);
  }
}

// Share links longer than this are left out of a build file: the game's limit on the
// field is undocumented, and the link is only a credit.
const MAX_BUILD_FILE_LINK = 2000;
// Travels with the file into the player's account and the game, so a build made here is
// never mistaken for an official one. The wording follows GGG's third-party policy.
const BUILD_FILE_DESCRIPTION = "Made with the wowiekowie.com passive-tree planner, a fan tool that isn't affiliated with or endorsed by Grinding Gear Games in any way.";

// Download the build as a *.build file for the game's Build Planner.
async function exportBuildFile() {
  if (!plannerUsable()) return;
  const classOption = selectedClass();
  const ascendancy = classOption?.ascendancies.find((option) => option.id === state.ascendancyId);
  const name = elements.buildName.value.trim() || `${ascendancy?.name || classOption?.name || 'Path of Exile 2'} build`;
  const page = `${window.location.origin}${window.location.pathname}`;
  const link = `${page}#build=${await encodeBuildCode(currentSharedBuild())}`;
  try {
    const file = formatBuildFile({
      name,
      link: link.length <= MAX_BUILD_FILE_LINK ? link : page,
      description: BUILD_FILE_DESCRIPTION,
      ascendancy_id: state.ascendancyId,
      allocated_node_ids: state.allocated,
    }, state.data);
    const url = URL.createObjectURL(new Blob([serializeBuildFile(file)], { type: 'application/json' }));
    const anchor = document.createElement('a');
    anchor.href = url;
    anchor.download = buildFileName(name);
    document.body.append(anchor);
    anchor.click();
    anchor.remove();
    window.setTimeout(() => URL.revokeObjectURL(url), 0);
    setShareStatus(`Downloaded ${anchor.download} with ${file.passives.length} ${file.passives.length === 1 ? 'passive' : 'passives'}.`);
  } catch (error) {
    if (!(error instanceof BuildFileError)) throw error;
    setShareStatus(error.message, true);
  }
}

/** @param {string} text a code, or a link carrying one */
async function importShared(text) {
  try {
    const build = await decodeBuildCode(text);
    const attempted = !state.buildsBusy && plannerUsable();
    // The share panel can sit below the fold, so the page status repeats the result.
    if (applyBuild(build, { report: setShareStatus, origin: 'shared', savedId: null })) setStatus(elements.shareStatus.textContent);
    return attempted;
  } catch (error) {
    setShareStatus(error instanceof Error ? error.message : 'That build code could not be read.', true);
    return true;
  }
}

// A share link (#build=<code>) loads its build once the tree is ready, then
// drops the code from the address after an import attempt so a reload keeps the
// visitor's own changes. If saved-build work is in progress, leave it to retry.
async function importFromLocation() {
  if (extractBuildCode(window.location.hash) === null) return;
  const sharePanel = elements.shareStatus.closest('details');
  if (sharePanel) sharePanel.open = true;
  const attempted = await importShared(window.location.hash);
  if (attempted) window.history.replaceState(null, '', window.location.pathname + window.location.search);
}

async function removeSavedBuild(build) {
  if (state.buildsBusy) return;
  if (!window.confirm(`Delete ${build.build_name} for ${build.character_name}?`)) return;

  setBuildsBusy(true);
  setSavedBuildStatus(`Deleting ${build.build_name}…`);
  try {
    await deleteBuild(build.id);
    state.savedBuilds = state.savedBuilds.filter((candidate) => candidate.id !== build.id);
    if (state.loadedBuildId === build.id) state.loadedBuildId = null;
    renderSavedBuilds();
    setSavedBuildStatus(`${build.build_name} deleted.`);
  } catch (error) {
    setSavedBuildStatus(savedBuildErrorText(error, 'The saved build could not be deleted.'), true);
  } finally {
    setBuildsBusy(false);
  }
}

// Clear route needs a usable planner and a computed route to clear.
function syncClearRoute() {
  elements.clearRoute.disabled = !plannerUsable() || !state.route;
}

function renderMustHaves() {
  const usable = plannerUsable();
  elements.mustHaveList.replaceChildren();
  for (const nodeId of state.mustHaves) {
    const name = nodeName(nodeId);
    const item = document.createElement('li');

    const focusButton = document.createElement('button');
    focusButton.type = 'button';
    focusButton.className = 'poe2-must-have-focus';
    focusButton.textContent = name;
    focusButton.setAttribute('aria-label', `Show ${name} on the tree`);
    focusButton.disabled = !usable;
    focusButton.addEventListener('click', () => centerNode(nodeId));

    const removeButton = document.createElement('button');
    removeButton.type = 'button';
    removeButton.className = 'poe2-must-have-remove';
    removeButton.textContent = 'Remove';
    removeButton.setAttribute('aria-label', `Remove ${name} from must-have passives`);
    removeButton.disabled = !usable;
    removeButton.addEventListener('click', () => setMustHave(nodeId, false));

    item.append(focusButton, removeButton);
    elements.mustHaveList.append(item);
  }
  // The list stays collapsed unless opened: the tree's halos already show the
  // marks, and a long list would push the route controls out of reach.
  const empty = state.mustHaves.size === 0;
  elements.mustHaveDetails.hidden = empty;
  if (empty) elements.mustHaveDetails.open = false;
  elements.mustHaveCount.textContent = state.mustHaves.size.toLocaleString();
  elements.mustHaveEmpty.hidden = !empty;
  elements.findRoute.disabled = !usable || empty;
  elements.findRoute.textContent = state.computing ? 'Computing…' : state.route?.stale ? 'Update route' : 'Find route';
  elements.routeControls.setAttribute('aria-busy', String(state.computing));
  elements.clearMustHaves.disabled = !usable || empty;
  scheduleDraftSave();
  renderConsidered();
  syncClearRoute();
  syncSavedBuildControls();
}

// Collapsed like the must-haves; each entry can be shown, promoted to a
// must-have or dropped.
function renderConsidered() {
  const usable = plannerUsable();
  elements.consideredList.replaceChildren();
  for (const nodeId of state.considered) {
    const name = nodeName(nodeId);
    const item = document.createElement('li');

    const focusButton = document.createElement('button');
    focusButton.type = 'button';
    focusButton.className = 'poe2-must-have-focus';
    focusButton.textContent = name;
    focusButton.setAttribute('aria-label', `Show ${name} on the tree`);
    focusButton.disabled = !usable;
    focusButton.addEventListener('click', () => centerNode(nodeId));

    const promoteButton = document.createElement('button');
    promoteButton.type = 'button';
    promoteButton.className = 'poe2-must-have-remove';
    promoteButton.textContent = 'Must-have';
    promoteButton.setAttribute('aria-label', `Make ${name} a must-have passive`);
    promoteButton.disabled = !usable;
    promoteButton.addEventListener('click', () => setMustHave(nodeId, true));

    const removeButton = document.createElement('button');
    removeButton.type = 'button';
    removeButton.className = 'poe2-must-have-remove';
    removeButton.textContent = 'Remove';
    removeButton.setAttribute('aria-label', `Remove ${name} from considered passives`);
    removeButton.disabled = !usable;
    removeButton.addEventListener('click', () => setConsidered(nodeId, false));

    item.append(focusButton, promoteButton, removeButton);
    elements.consideredList.append(item);
  }
  const empty = state.considered.size === 0;
  elements.consideredDetails.hidden = empty;
  if (empty) elements.consideredDetails.open = false;
  elements.consideredCount.textContent = state.considered.size.toLocaleString();
  elements.clearConsidered.disabled = !usable || empty;
}

function renderRouteSummary() {
  const route = state.route;
  elements.routeSummary.replaceChildren();
  elements.routeSummary.hidden = !route;
  elements.routeSummary.classList.toggle('is-stale', Boolean(route?.stale));
  syncClearRoute();
  if (!route) return;
  const title = document.createElement('p');
  title.className = 'poe2-route-summary__title';
  if (route.stale) title.textContent = 'Last computed route (out of date)';
  else title.textContent = route.exact ? 'Shortest route' : 'Route found (not proven shortest)';
  const counts = document.createElement('p');
  counts.textContent = `${plural(route.nodeCount, 'route node')}: ${plural(route.passive, 'passive point')} and ${plural(route.ascendancy, 'ascendancy point')}.`;
  elements.routeSummary.append(title, counts);
  if (!route.exact && !route.stale) {
    const note = document.createElement('p');
    note.className = 'poe2-route-summary__note';
    note.textContent = 'This set is too large for the exact search, so the route is short but not proven shortest.';
    elements.routeSummary.append(note);
  }
  if (route.stale) {
    const note = document.createElement('p');
    note.className = 'poe2-route-summary__note';
    note.textContent = 'Must-haves or allocations changed since this route was computed. Update the route to use the current choices.';
    elements.routeSummary.append(note);
  }
}

function renderNetBonuses() {
  elements.bonusSummary.replaceChildren();
  if (!state.model || state.allocated.size === 0) {
    const empty = document.createElement('p');
    empty.className = 'poe2-bonus-empty';
    empty.textContent = 'No passives allocated yet.';
    elements.bonusSummary.append(empty);
    return;
  }

  const summary = summarizeRouteBonuses(state.model, [...state.allocated]);
  const groups = [
    { title: 'Summed totals', entries: summary.totals },
    { title: 'Preserved stat lines', entries: summary.unsummed },
    { title: 'Keystones', entries: summary.keystones },
    { title: 'Notables', entries: summary.notables },
  ];

  for (const group of groups) {
    if (group.entries.length === 0) continue;
    const section = document.createElement('section');
    section.className = 'poe2-bonus-group';
    const heading = document.createElement('h4');
    heading.textContent = group.title;
    const list = document.createElement('ul');
    list.className = 'poe2-bonus-list';
    for (const entry of group.entries) {
      const item = document.createElement('li');
      const text = document.createElement('span');
      text.className = 'poe2-bonus-text';
      text.textContent = typeof entry === 'string' ? readableStat(entry) : ('text' in entry ? readableStat(entry.text) : entry.name);
      item.append(text);
      if (typeof entry !== 'string' && 'count' in entry && entry.count > 1) {
        const count = document.createElement('span');
        count.className = 'poe2-bonus-count';
        count.textContent = `×${entry.count}`;
        count.setAttribute('aria-label', `repeated ${entry.count} times`);
        item.append(count);
      }
      list.append(item);
    }
    section.append(heading, list);
    elements.bonusSummary.append(section);
  }

  if (elements.bonusSummary.childElementCount === 0) {
    const empty = document.createElement('p');
    empty.className = 'poe2-bonus-empty';
    empty.textContent = 'The allocated passives have no listed bonuses.';
    elements.bonusSummary.append(empty);
  }
}

function setInventoryStatus(message, error = false) {
  elements.inventoryStatus.textContent = message;
  elements.inventoryStatus.classList.toggle('is-error', error);
}

function inventorySlotLabel(slot) {
  return INVENTORY_SLOTS.find(([id]) => id === slot)?.[1] || slot;
}

function emptyInventoryItem(slot) {
  return {
    slot,
    name: '',
    equipped: true,
    armour: 0,
    evasion: 0,
    energy_shield: 0,
    weapon: null,
  };
}

function inventoryNumber(form, name, label) {
  const control = form.elements.namedItem(name);
  const value = control instanceof HTMLInputElement ? control.value.trim() : '';
  if (value === '') throw new InventoryError(`${label} is required.`);
  return Number(value);
}

function inventoryField(container, slot, name, label, value, options = {}) {
  const wrapper = document.createElement('label');
  wrapper.htmlFor = `poe2-${slot}-${name}`;
  const text = document.createElement('span');
  text.textContent = label;
  const input = document.createElement('input');
  input.id = wrapper.htmlFor;
  input.name = name;
  input.type = options.type || 'number';
  input.value = String(value);
  if (options.type === 'text') {
    input.autocomplete = 'off';
  } else {
    input.min = '0';
    input.max = options.max || '1000000';
    input.step = options.step || '1';
    input.inputMode = options.step === '0.01' ? 'decimal' : 'numeric';
  }
  wrapper.append(text, input);
  container.append(wrapper);
  return input;
}

function readInventoryForm(form) {
  const slot = form.dataset.slot;
  const current = state.inventory.find((item) => item.slot === slot);
  if (!current) throw new InventoryError(`${inventorySlotLabel(slot)} is no longer present.`);
  const nameControl = form.elements.namedItem('name');
  const weaponControl = form.elements.namedItem('has_weapon');
  const weapon = slot === 'main_hand' && weaponControl instanceof HTMLInputElement && weaponControl.checked
    ? {
        physical_min: inventoryNumber(form, 'physical_min', 'Physical damage minimum'),
        physical_max: inventoryNumber(form, 'physical_max', 'Physical damage maximum'),
        attacks_per_second: inventoryNumber(form, 'attacks_per_second', 'Attacks per second'),
      }
    : null;
  return {
    slot,
    name: nameControl instanceof HTMLInputElement ? nameControl.value : '',
    equipped: current.equipped,
    armour: inventoryNumber(form, 'armour', 'Armour'),
    evasion: inventoryNumber(form, 'evasion', 'Evasion'),
    energy_shield: inventoryNumber(form, 'energy_shield', 'Energy Shield'),
    weapon,
  };
}

function commitInventoryForm(form, announce = false) {
  try {
    const item = readInventoryForm(form);
    const next = state.inventory.map((candidate) => candidate.slot === item.slot ? item : candidate);
    state.inventory = normalizeInventory(next);
    renderInventoryComparison();
    scheduleDraftSave();
    setInventoryStatus(announce ? `${inventorySlotLabel(item.slot)} values applied.` : '');
    return true;
  } catch (error) {
    const message = error instanceof Error ? error.message : 'Enter valid equipment values.';
    setInventoryStatus(`${message} The last valid estimate is still shown.`, true);
    return false;
  }
}

function renderInventoryManager() {
  elements.inventorySlots.replaceChildren();
  for (const [slot, label] of INVENTORY_SLOTS) {
    const item = state.inventory.find((candidate) => candidate.slot === slot);
    const section = document.createElement('section');
    section.className = 'poe2-inventory-slot';
    const heading = document.createElement('h4');
    heading.textContent = label;
    section.append(heading);

    if (!item) {
      const empty = document.createElement('p');
      empty.className = 'poe2-inventory-empty';
      empty.textContent = 'Empty slot';
      const add = document.createElement('button');
      add.type = 'button';
      add.textContent = 'Add item';
      add.setAttribute('aria-label', `Add item to ${label}`);
      add.addEventListener('click', () => {
        try {
          state.inventory = normalizeInventory([...state.inventory, emptyInventoryItem(slot)]);
          renderInventoryManager();
          renderInventoryComparison();
          setInventoryStatus(`${label} item added. Enter its final displayed values.`);
          const firstInput = elements.inventorySlots.querySelector(`[data-slot="${slot}"] input`);
          if (firstInput instanceof HTMLInputElement) firstInput.focus();
        } catch (error) {
          setInventoryStatus(error instanceof Error ? error.message : 'The item could not be added.', true);
        }
      });
      section.append(empty, add);
      elements.inventorySlots.append(section);
      continue;
    }

    const equipped = document.createElement('p');
    equipped.className = 'poe2-inventory-equipped';
    equipped.textContent = item.equipped ? 'Equipped' : 'Unequipped (excluded from estimates)';
    section.append(equipped);

    const form = document.createElement('form');
    form.className = 'poe2-inventory-form';
    form.dataset.slot = slot;
    inventoryField(form, slot, 'name', 'Item name', item.name, { type: 'text' });
    const defenses = document.createElement('fieldset');
    defenses.className = 'poe2-inventory-values';
    const defenseLegend = document.createElement('legend');
    defenseLegend.textContent = 'Final displayed defenses';
    defenses.append(defenseLegend);
    inventoryField(defenses, slot, 'armour', 'Armour', item.armour);
    inventoryField(defenses, slot, 'evasion', 'Evasion', item.evasion);
    inventoryField(defenses, slot, 'energy_shield', 'Energy Shield', item.energy_shield);
    form.append(defenses);

    if (slot === 'main_hand') {
      const weaponToggle = document.createElement('label');
      weaponToggle.className = 'poe2-inventory-check';
      const weaponInput = document.createElement('input');
      weaponInput.type = 'checkbox';
      weaponInput.name = 'has_weapon';
      weaponInput.checked = item.weapon !== null;
      const weaponText = document.createElement('span');
      weaponText.textContent = 'Include main-hand weapon values';
      weaponToggle.append(weaponInput, weaponText);
      form.append(weaponToggle);

      const weaponFields = document.createElement('fieldset');
      weaponFields.className = 'poe2-inventory-values poe2-inventory-weapon';
      weaponFields.disabled = item.weapon === null;
      const weaponLegend = document.createElement('legend');
      weaponLegend.textContent = 'Final displayed weapon values';
      weaponFields.append(weaponLegend);
      inventoryField(weaponFields, slot, 'physical_min', 'Physical minimum', item.weapon?.physical_min ?? 0);
      inventoryField(weaponFields, slot, 'physical_max', 'Physical maximum', item.weapon?.physical_max ?? 0);
      inventoryField(weaponFields, slot, 'attacks_per_second', 'Attacks per second', item.weapon?.attacks_per_second ?? 1, { max: '100', step: '0.01' });
      form.append(weaponFields);
      weaponInput.addEventListener('change', () => {
        weaponFields.disabled = !weaponInput.checked;
        commitInventoryForm(form);
      });
    }

    const apply = document.createElement('button');
    apply.type = 'submit';
    apply.textContent = 'Apply values';
    form.append(apply);
    form.addEventListener('input', (event) => {
      if (!(event.target instanceof HTMLInputElement) || event.target.name === 'has_weapon') return;
      commitInventoryForm(form);
    });
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      if (commitInventoryForm(form, true)) renderInventoryManager();
    });
    section.append(form);

    const actions = document.createElement('div');
    actions.className = 'poe2-inventory-actions';
    const toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.textContent = item.equipped ? 'Unequip' : 'Equip';
    toggle.setAttribute('aria-label', `${item.equipped ? 'Unequip' : 'Equip'} ${item.name || label}`);
    toggle.addEventListener('click', () => {
      state.inventory = normalizeInventory(state.inventory.map((candidate) => candidate.slot === slot
        ? { ...candidate, equipped: !candidate.equipped }
        : candidate));
      renderInventoryManager();
      renderInventoryComparison();
      setInventoryStatus(`${label} ${item.equipped ? 'unequipped' : 'equipped'}.`);
    });
    const remove = document.createElement('button');
    remove.type = 'button';
    remove.className = 'poe2-inventory-remove';
    remove.textContent = 'Remove';
    remove.setAttribute('aria-label', `Remove ${item.name || `item from ${label}`}`);
    remove.addEventListener('click', () => {
      state.inventory = normalizeInventory(state.inventory.filter((candidate) => candidate.slot !== slot));
      renderInventoryManager();
      renderInventoryComparison();
      setInventoryStatus(`${label} item removed.`);
    });
    actions.append(toggle, remove);
    section.append(actions);
    elements.inventorySlots.append(section);
  }
}

function formatInventoryValue(value, key, delta = false) {
  if (value === null) return '—';
  const formatted = value.toLocaleString(undefined, {
    minimumFractionDigits: key === 'attacks_per_second' ? 2 : 0,
    maximumFractionDigits: 2,
  });
  return delta && value > 0 ? `+${formatted}` : formatted;
}

function appendInventorySources(title, entries, emptyText) {
  const section = document.createElement('section');
  const heading = document.createElement('h4');
  heading.textContent = title;
  section.append(heading);
  if (entries.length === 0) {
    const empty = document.createElement('p');
    empty.className = 'poe2-inventory-empty';
    empty.textContent = emptyText;
    section.append(empty);
  } else {
    const list = document.createElement('ul');
    for (const source of entries) {
      const item = document.createElement('li');
      item.textContent = `${source.node_name || `Node ${source.node_id}`}: ${source.text}`;
      list.append(item);
    }
    section.append(list);
  }
  elements.inventorySources.append(section);
}

function renderInventoryComparison() {
  elements.inventoryComparison.replaceChildren();
  elements.inventorySources.replaceChildren();
  const comparison = calculateInventoryStats(state.inventory, state.model?.nodes || [], state.allocated);

  if (state.inventory.length === 0) {
    const empty = document.createElement('p');
    empty.className = 'poe2-inventory-empty';
    empty.textContent = 'No equipment entered. Defense starts at zero and no weapon estimate is available.';
    elements.inventoryComparison.append(empty);
  }

  for (const [groupName, metricDefinitions] of Object.entries(INVENTORY_METRICS)) {
    const section = document.createElement('section');
    section.className = 'poe2-comparison-group';
    const heading = document.createElement('h4');
    heading.textContent = groupName;
    section.append(heading);
    if (groupName === 'Offense' && comparison.metrics.find((metric) => metric.key === 'physical_dps')?.baseline === null) {
      const empty = document.createElement('p');
      empty.className = 'poe2-inventory-empty';
      empty.textContent = 'No equipped main-hand weapon with weapon values.';
      section.append(empty);
    }
    const table = document.createElement('table');
    const head = document.createElement('thead');
    const headRow = document.createElement('tr');
    for (const label of ['Metric', 'Equipment', 'With allocated passives', 'Change']) {
      const cell = document.createElement('th');
      cell.scope = 'col';
      cell.textContent = label;
      headRow.append(cell);
    }
    head.append(headRow);
    const body = document.createElement('tbody');
    for (const [key, label] of metricDefinitions) {
      const metric = comparison.metrics.find((candidate) => candidate.key === key);
      if (!metric) continue;
      const row = document.createElement('tr');
      const metricCell = document.createElement('th');
      metricCell.scope = 'row';
      metricCell.textContent = label;
      row.append(metricCell);
      for (const [column, columnLabel] of [['baseline', 'Equipment'], ['total', 'With allocated passives'], ['delta', 'Change']]) {
        const cell = document.createElement('td');
        cell.dataset.label = columnLabel;
        cell.textContent = formatInventoryValue(metric[column], key, column === 'delta');
        if (column === 'delta' && metric.delta !== null) {
          cell.classList.toggle('is-positive', metric.delta > 0);
          cell.classList.toggle('is-negative', metric.delta < 0);
        }
        row.append(cell);
      }
      body.append(row);
    }
    table.append(head, body);
    section.append(table);
    elements.inventoryComparison.append(section);
  }

  appendInventorySources('Applied passive sources', comparison.applied, 'No supported allocated passive modifiers are applied.');
  appendInventorySources('Unsupported allocated passive text', comparison.unsupported, 'No unsupported allocated passive text.');
}

// Called whenever must-haves or allocations change outside route computation.
function invalidateRoute() {
  if (!state.route || state.route.stale) return;
  state.route.stale = true;
  renderRouteSummary();
  renderMustHaves();
  setRouteStatus('Route is out of date. Update it to use the current choices.');
}

function setMustHave(nodeId, marked) {
  if (!state.model || !state.nodeById.has(nodeId) || state.rootIds.has(nodeId)) return;
  if (marked === state.mustHaves.has(nodeId)) return;
  if (marked) {
    state.mustHaves.add(nodeId);
    state.considered.delete(nodeId);
  } else {
    state.mustHaves.delete(nodeId);
  }
  const parts = state.nodeElements.get(nodeId);
  if (parts) paintNode(nodeId, parts, currentAvailability());
  renderMustHaves();
  invalidateRoute();
  updateDetails();
  setStatus(`${nodeName(nodeId)} ${marked ? 'marked as' : 'removed from'} must-have passives.`);
}

function setConsidered(nodeId, marked) {
  if (!state.model || !state.nodeById.has(nodeId) || state.rootIds.has(nodeId)) return;
  if (marked === state.considered.has(nodeId)) return;
  const wasMustHave = marked && state.mustHaves.delete(nodeId);
  if (marked) state.considered.add(nodeId);
  else state.considered.delete(nodeId);
  const parts = state.nodeElements.get(nodeId);
  if (parts) paintNode(nodeId, parts, currentAvailability());
  renderMustHaves();
  if (wasMustHave) invalidateRoute();
  updateDetails();
  setStatus(`${nodeName(nodeId)} ${marked ? 'added to' : 'removed from'} considered passives.`);
}

function clearConsidered() {
  if (state.considered.size === 0) return;
  const ids = [...state.considered];
  state.considered.clear();
  if (state.model) {
    const available = currentAvailability();
    for (const id of ids) {
      const parts = state.nodeElements.get(id);
      if (parts) paintNode(id, parts, available);
    }
  }
  renderMustHaves();
  updateDetails();
  setStatus(`${plural(ids.length, 'considered passive')} cleared.`);
}

function clearMustHaves() {
  if (state.mustHaves.size === 0) return;
  const ids = [...state.mustHaves];
  state.mustHaves.clear();
  if (state.model) {
    const available = currentAvailability();
    for (const id of ids) {
      const parts = state.nodeElements.get(id);
      if (parts) paintNode(id, parts, available);
    }
  }
  renderMustHaves();
  invalidateRoute();
  updateDetails();
  setStatus('All must-have passives cleared.');
}

// Drops the computed route and its allocation; must-haves are kept so the
// route can be found again.
function clearRoute() {
  if (!state.model || state.computing || !state.route) return;
  setAllocation(new Set());
  state.route = null;
  renderRouteSummary();
  updateGraphState();
  renderMustHaves();
  setRouteStatus('Route cleared. Must-have passives are still marked.');
  setStatus('Route cleared. Allocations reset; must-have passives are kept.');
}

function nextPaint() {
  return new Promise((resolve) => {
    requestAnimationFrame(() => setTimeout(resolve, 0));
  });
}

async function computeRoute() {
  if (!state.model || state.computing || state.mustHaves.size === 0) return;
  const model = state.model;
  const mustHaves = [...state.mustHaves];
  state.computing = true;
  renderMustHaves();
  updateDetails();
  const computingMessage = `Computing a route through ${plural(mustHaves.length, 'must-have passive')}…`;
  setRouteStatus(computingMessage);
  setStatus(computingMessage);
  try {
    await nextPaint();
    // The build may have changed while the status painted.
    if (state.model !== model) return;
    const result = findMinimalRoute(model, mustHaves);
    if (!result.ok) {
      state.route = null;
      renderRouteSummary();
      const message = result.reason || 'No route could be found for these must-have passives.';
      setRouteStatus(message, true);
      setStatus(message, true);
      return;
    }
    setAllocation(new Set(result.nodeIds));
    updateGraphState();
    // Only an exact result is proven shortest; the fallback is disclosed as such.
    const exact = result.exact === true;
    state.route = {
      nodeCount: result.nodeIds.length,
      passive: result.pointCost.passive,
      ascendancy: result.pointCost.ascendancy,
      exact,
      stale: false,
    };
    renderRouteSummary();
    const message = exact
      ? `Shortest route found: ${plural(result.nodeIds.length, 'node')} allocated.`
      : `Route found, but not proven shortest: ${plural(result.nodeIds.length, 'node')} allocated.`;
    setRouteStatus(message);
    setStatus(message);
  } catch (error) {
    state.route = null;
    renderRouteSummary();
    const message = error instanceof Error ? error.message : 'No route could be computed.';
    setRouteStatus(message, true);
    setStatus(message, true);
  } finally {
    state.computing = false;
    renderMustHaves();
    updateDetails();
  }
}

function replaceOptions(select, options) {
  select.replaceChildren();
  for (const optionData of options) {
    const option = document.createElement('option');
    option.value = optionData.id;
    option.textContent = optionData.name;
    select.append(option);
  }
}

function selectedClass() {
  return state.data?.classes.find((option) => option.id === elements.classSelect.value) || null;
}

function populateAscendancies(preferredId = '') {
  const classOption = selectedClass();
  const options = [{ id: '', name: 'No ascendancy' }];
  if (classOption) options.push(...classOption.ascendancies);
  replaceOptions(elements.ascendancySelect, options);
  elements.ascendancySelect.value = options.some((option) => option.id === preferredId) ? preferredId : '';
}

function resizeNode(parts, scale, showArt, density) {
  const radius = Math.max(parts.radius, Math.max(0.55, parts.screenRadius * density) / scale);
  const shown = shownRadius(parts, radius, showArt);
  // With art showing, the body circle becomes the hit target and the
  // selection ring just outside the frame.
  parts.circle.setAttribute('r', String(shown === radius ? radius : shown * 1.08));
  if (parts.kindRing) parts.kindRing.setAttribute('r', String(radius * 0.55));
  if (parts.halo) parts.halo.setAttribute('r', String(haloRadius(shown, scale)));
  parts.label.setAttribute('y', String(-shown - 14));
}

function applyTransform() {
  const { x, y, scale } = state.view;
  elements.viewport.setAttribute('transform', `translate(${x} ${y}) scale(${scale})`);
  // Panning changes only the viewport transform. Resize glyphs only on zoom.
  if (state.renderedScale === scale) return;
  state.renderedScale = scale;
  const showArt = scale >= ART_MIN_SCALE;
  elements.tree.classList.toggle('is-art', showArt);
  const density = Math.min(1, scale / 0.025);
  elements.tree.style.setProperty('--poe2-node-stroke', String(0.4 * density));
  elements.tree.style.setProperty('--poe2-edge-stroke', String(0.35 * density));
  for (const parts of state.nodeElements.values()) resizeNode(parts, scale, showArt, density);
}

// The radius a node is drawn at: its frame when art is showing, else its dot.
function shownRadius(parts, dotRadius, showArt) {
  return showArt && parts.group.classList.contains('has-art') && parts.artRadius ? parts.artRadius : dotRadius;
}

// A must-have halo stays at least 6 screen pixels wider than its node, so it
// still reads at whole-tree zoom where nodes shrink to 2-pixel dots.
function haloRadius(radius, scale) {
  return radius + Math.max(radius * 0.3, 6 / scale);
}

function svgSize() {
  const rect = elements.tree.getBoundingClientRect();
  return { width: Math.max(rect.width, 1), height: Math.max(rect.height, 1) };
}

// Fit frames the passives in play rather than the whole tree: a margin of this
// share of their extent per side, at least FIT_MIN_MARGIN world units, and no
// closer than FIT_MAX_SCALE so a lone node keeps its neighbours in view.
const FIT_MARGIN = 0.12;
const FIT_MIN_MARGIN = 250;
const FIT_MAX_SCALE = 0.6;

// The allocated and must-have nodes with the start they grow from, padded by
// the fit margin; null when nothing is chosen.
function selectionBounds() {
  const chosen = [...state.allocated, ...state.mustHaves];
  if (chosen.length === 0) return null;
  let minX = Infinity;
  let minY = Infinity;
  let maxX = -Infinity;
  let maxY = -Infinity;
  for (const id of [...chosen, ...state.rootIds]) {
    const node = state.nodeById.get(id);
    if (!node) continue;
    const radius = nodeRadius(node);
    minX = Math.min(minX, node.x - radius);
    minY = Math.min(minY, node.y - radius);
    maxX = Math.max(maxX, node.x + radius);
    maxY = Math.max(maxY, node.y + radius);
  }
  if (!Number.isFinite(minX)) return null;
  const margin = Math.max(FIT_MIN_MARGIN, Math.max(maxX - minX, maxY - minY) * FIT_MARGIN);
  return { minX: minX - margin, minY: minY - margin, maxX: maxX + margin, maxY: maxY + margin };
}

function scaleForBounds(bounds, width, height) {
  const padding = Math.min(32, width / 4, height / 4);
  return Math.min(
    (width - padding) / Math.max(bounds.maxX - bounds.minX, 1),
    (height - padding) / Math.max(bounds.maxY - bounds.minY, 1),
  );
}

function refreshFitScale(width, height) {
  state.fitScale = Math.min(MAX_SCALE, scaleForBounds(state.bounds, width, height));
}

function fitTree() {
  if (!state.bounds) return;
  const { width, height } = svgSize();
  refreshFitScale(width, height);
  const selection = selectionBounds();
  const target = selection || state.bounds;
  state.view.scale = selection
    ? Math.max(state.fitScale, Math.min(FIT_MAX_SCALE, scaleForBounds(selection, width, height)))
    : state.fitScale;
  state.view.x = width / 2 - ((target.minX + target.maxX) / 2) * state.view.scale;
  state.view.y = height / 2 - ((target.minY + target.maxY) / 2) * state.view.scale;
  state.viewFitted = true;
  state.viewSize = { width, height };
  hideTooltip();
  applyTransform();
}

function zoomAt(factor, screenX, screenY) {
  if (!state.model) return;
  const oldScale = state.view.scale;
  const nextScale = Math.max(Math.min(MIN_SCALE, state.fitScale), Math.min(MAX_SCALE, oldScale * factor));
  if (nextScale === oldScale) return;
  const worldX = (screenX - state.view.x) / oldScale;
  const worldY = (screenY - state.view.y) / oldScale;
  state.view.scale = nextScale;
  state.view.x = screenX - worldX * nextScale;
  state.view.y = screenY - worldY * nextScale;
  state.viewFitted = false;
  applyTransform();
}

function nodeRadius(node) {
  if (node.kind === 'classStart' || node.kind === 'ascendancyStart') return 46;
  if (node.kind === 'keystone') return 38;
  if (node.kind === 'notable' || node.kind === 'jewelSocket') return 30;
  return 21;
}

function frameFamily(node) {
  if (node.kind === 'classStart') return null;
  if (node.kind === 'ascendancyStart') return 'AscendancyStartNode';
  if (node.domain === 'ascendancy') return node.kind === 'notable' ? 'AscendancyFrameNotable' : 'AscendancyFrameNormal';
  if (node.kind === 'keystone') return 'KeystoneFrame';
  if (node.kind === 'notable') return 'NotableFrame';
  if (node.kind === 'jewelSocket') return 'JewelFrame';
  return 'PSSkillFrame';
}

// One <symbol> per sheet rectangle, created on first use; the large backdrop
// illustrations are drawn through these so their sheets are never copied.
const artSymbols = new Map();
function artSymbol(image, rect) {
  const key = `${image.url}#${rect.join(',')}`;
  let id = artSymbols.get(key);
  if (id) return id;
  id = `poe2-art-${artSymbols.size}`;
  const symbol = document.createElementNS(SVG_NS, 'symbol');
  symbol.id = id;
  symbol.setAttribute('viewBox', rect.join(' '));
  const sheet = document.createElementNS(SVG_NS, 'image');
  sheet.setAttribute('href', image.url);
  sheet.setAttribute('width', String(image.w));
  sheet.setAttribute('height', String(image.h));
  sheet.setAttribute('preserveAspectRatio', 'none');
  symbol.append(sheet);
  elements.artDefs.append(symbol);
  artSymbols.set(key, id);
  return id;
}

// A sprite centred on (x, y) in world units, sized from its sheet rectangle.
function artUse(image, rect, className, x = 0, y = 0) {
  const use = document.createElementNS(SVG_NS, 'use');
  const width = rect[2] * ART_UNITS;
  const height = rect[3] * ART_UNITS;
  use.setAttribute('class', className);
  use.setAttribute('href', `#${artSymbol(image, rect)}`);
  use.setAttribute('x', String(x - width / 2));
  use.setAttribute('y', String(y - height / 2));
  use.setAttribute('width', String(width));
  use.setAttribute('height', String(height));
  return use;
}

// Node sprites are cut out of their sheets once each, into data: URLs (the
// site CSP allows data: images but not blob:). Thousands of <image> elements
// showing small bitmaps pan far faster than <use>s that crop a whole sheet.
// Cutting runs in short slices of work so loading never blocks the page.
const SLICE_BUDGET_MS = 8;
const artSlices = new Map();
const sheetLoads = new Map();
const sliceQueue = [];
let sliceTimer = 0;

function loadSheet(url) {
  let load = sheetLoads.get(url);
  if (!load) {
    load = new Promise((resolve, reject) => {
      const sheet = new Image();
      sheet.onload = () => resolve(sheet);
      sheet.onerror = () => reject(new Error(`Could not load ${url}`));
      sheet.src = url;
    });
    sheetLoads.set(url, load);
  }
  return load;
}

async function drainSlices() {
  sliceTimer = 0;
  const started = performance.now();
  while (sliceQueue.length > 0 && performance.now() - started < SLICE_BUDGET_MS) {
    const { key, image, rect } = sliceQueue.shift();
    let sheet;
    try {
      sheet = await loadSheet(image.url);
    } catch {
      continue;
    }
    const canvas = document.createElement('canvas');
    canvas.width = rect[2];
    canvas.height = rect[3];
    canvas.getContext('2d').drawImage(sheet, rect[0], rect[1], rect[2], rect[3], 0, 0, rect[2], rect[3]);
    const url = canvas.toDataURL('image/png');
    const waiting = artSlices.get(key);
    artSlices.set(key, url);
    for (const element of waiting) applySprite(element, key, url);
  }
  if (sliceQueue.length > 0) sliceTimer = window.setTimeout(drainSlices);
}

function setFrameArtAvailable(element, available) {
  if (!element.classList.contains('poe2-node-frame')) return;
  const group = element.parentElement;
  if (!group) return;
  group.classList.toggle('has-art', available);
  const parts = state.nodeElements.get(group.dataset.nodeId);
  if (!parts) return;
  const { scale } = state.view;
  resizeNode(parts, scale, elements.tree.classList.contains('is-art'), Math.min(1, scale / 0.025));
}

function applySprite(element, key, url) {
  if (element.dataset.sprite !== key) return;
  element.setAttribute('href', url);
  setFrameArtAvailable(element, true);
}

// Points a node <image> at a sprite; it fills in once the sprite is cut.
function setSprite(element, image, rect) {
  const key = `${image.url}#${rect.join(',')}`;
  element.dataset.sprite = key;
  element.removeAttribute('href');
  setFrameArtAvailable(element, false);
  const slice = artSlices.get(key);
  if (typeof slice === 'string') {
    applySprite(element, key, slice);
  } else if (slice) {
    slice.push(element);
  } else {
    artSlices.set(key, [element]);
    sliceQueue.push({ key, image, rect });
    if (!sliceTimer) sliceTimer = window.setTimeout(drainSlices);
  }
}

function spriteImage(image, rect, className) {
  const element = document.createElementNS(SVG_NS, 'image');
  const width = rect[2] * ART_UNITS;
  const height = rect[3] * ART_UNITS;
  element.setAttribute('class', className);
  element.setAttribute('x', String(-width / 2));
  element.setAttribute('y', String(-height / 2));
  element.setAttribute('width', String(width));
  element.setAttribute('height', String(height));
  element.setAttribute('preserveAspectRatio', 'none');
  setSprite(element, image, rect);
  return element;
}

// Inside the start ring: the selected ascendancy's illustration under its
// moved cluster, else the class's own. Both sheets are pre-cut circles.
function renderBackdrop() {
  elements.backdrop.replaceChildren();
  const classArt = TREE_ART.classes[state.classId];
  const classSheet = TREE_ART.images.classes[state.classId];
  if (classArt && classSheet) {
    const ascendancy = classArt.ascendancies[state.ascendancyId];
    elements.backdrop.append(ascendancy
      ? artUse(classSheet, ascendancy.rect, 'poe2-ascendancy-art')
      : artUse(classSheet, classArt.base.rect, 'poe2-class-art'));
  }
  elements.backdrop.append(artUse(TREE_ART.images.groupBackground, TREE_ART.startRing, 'poe2-start-ring'));
}

// The game shows the selected ascendancy inside the start ring, not at its
// export position beyond the main tree: its cluster centre (start node plus
// ascendancy offset) moves onto the origin, which puts the ascendancy start
// just inside its class start. Only drawing moves; the model is untouched.
function ascendancyShift() {
  const ascendancy = TREE_ART.classes[state.classId]?.ascendancies[state.ascendancyId];
  return ascendancy ? { x: ascendancy.x, y: ascendancy.y } : null;
}

// Export coordinates are rounded, so allow a small absolute radius error.
// SVG's positive sweep follows the positive cross product in its y-down axes.
function edgeArcPath(from, to, arc) {
  if (!arc || !Number.isFinite(arc.orbitX) || !Number.isFinite(arc.orbitY)) return null;
  const ax = from.x - arc.orbitX;
  const ay = from.y - arc.orbitY;
  const bx = to.x - arc.orbitX;
  const by = to.y - arc.orbitY;
  const radius = Math.hypot(ax, ay);
  const endRadius = Math.hypot(bx, by);
  const chord = Math.hypot(to.x - from.x, to.y - from.y);
  if (radius === 0 || chord === 0 || chord > 2 * radius + 0.2 || Math.abs(radius - endRadius) > 0.2) return null;
  const arcRadius = Math.max(radius, chord / 2);
  const sweep = ax * by - ay * bx >= 0 ? 1 : 0;
  return `M ${from.x} ${from.y} A ${arcRadius} ${arcRadius} 0 0 ${sweep} ${to.x} ${to.y}`;
}

function buildGraph(focusNodeId = null) {
  hideTooltip();
  elements.edgeLayer.replaceChildren();
  elements.nodeLayer.replaceChildren();
  state.nodeElements.clear();
  state.edgeElements = [];
  const shift = ascendancyShift();
  const drawnNodes = state.model.nodes.map((node) => (shift && node.domain === 'ascendancy'
    ? { ...node, x: node.x - shift.x, y: node.y - shift.y }
    : node));
  state.nodeById = new Map(drawnNodes.map((node) => [node.id, node]));
  renderBackdrop();

  let minX = Infinity;
  let minY = Infinity;
  let maxX = -Infinity;
  let maxY = -Infinity;
  for (const node of drawnNodes) {
    // Measure every drawn node, the selected ascendancy included.
    const radius = nodeRadius(node);
    minX = Math.min(minX, node.x - radius);
    minY = Math.min(minY, node.y - radius);
    maxX = Math.max(maxX, node.x + radius);
    maxY = Math.max(maxY, node.y + radius);
  }
  state.bounds = { minX, minY, maxX, maxY };

  const edgeFragment = document.createDocumentFragment();
  const hiddenConnections = new Set(TREE_ART.hiddenConnections);
  for (const [edgeIndex, [fromId, toId]] of state.model.edges.entries()) {
    const from = state.nodeById.get(fromId);
    const to = state.nodeById.get(toId);
    // Hidden connections remain in the allocation model but are not drawn.
    if (hiddenConnections.has(toId)) continue;
    // The class-to-ascendancy link only joins the two allocation trees; the
    // game draws no line across the map for it.
    if (from.domain !== to.domain) continue;
    let arc = state.model.edgeArcs?.[edgeIndex];
    if (arc && shift && from.domain === 'ascendancy') arc = { ...arc, orbitX: arc.orbitX - shift.x, orbitY: arc.orbitY - shift.y };
    const path = edgeArcPath(from, to, arc);
    const edge = document.createElementNS(SVG_NS, path ? 'path' : 'line');
    edge.setAttribute('class', 'poe2-edge');
    if (path) {
      edge.setAttribute('d', path);
    } else {
      edge.setAttribute('x1', String(from.x));
      edge.setAttribute('y1', String(from.y));
      edge.setAttribute('x2', String(to.x));
      edge.setAttribute('y2', String(to.y));
    }
    edgeFragment.append(edge);
    state.edgeElements.push({ element: edge, fromId, toId });
  }
  elements.edgeLayer.append(edgeFragment);

  // Root and ascendancy membership never change within a model, so those
  // classes are written once here. Selection is delegated to the tree element.
  const nodeFragment = document.createDocumentFragment();
  for (const node of drawnNodes) {
    const isRoot = state.rootIds.has(node.id);
    const radius = nodeRadius(node);
    const kindClass = { notable: 'is-notable', keystone: 'is-keystone', jewelSocket: 'is-jewel-socket' }[node.kind];
    // At 0.01 zoom, even two largest markers plus their outlines fit inside
    // the 2px gap between neighbours 200 world units apart.
    const screenRadius = isRoot || node.kind === 'keystone' ? 2.25
      : node.kind === 'notable' ? 2 : node.kind === 'jewelSocket' ? 1.8 : 1.5;
    const group = document.createElementNS(SVG_NS, 'g');
    group.setAttribute('class', `poe2-node${kindClass ? ` ${kindClass}` : ''}${isRoot ? ' is-root' : ''}${node.domain === 'ascendancy' ? ' is-ascendancy' : ''}`);
    group.setAttribute('transform', `translate(${node.x} ${node.y})`);
    group.setAttribute('role', 'button');
    group.setAttribute('tabindex', isRoot ? '0' : '-1');
    group.setAttribute('aria-label', `${node.name || `Node ${node.id}`}, ${node.domain} node`);
    group.dataset.nodeId = node.id;

    const circle = document.createElementNS(SVG_NS, 'circle');
    circle.setAttribute('class', 'poe2-node-body');
    circle.setAttribute('r', String(radius));
    group.append(circle);

    // The inner kind outline keeps its colour when state changes recolour
    // the outer circle (including allocated ascendancy must-have nodes).
    let kindRing = null;
    if (kindClass) {
      kindRing = document.createElementNS(SVG_NS, 'circle');
      kindRing.setAttribute('class', 'poe2-node-kind');
      kindRing.setAttribute('r', String(radius * 0.55));
      group.append(kindRing);
    }

    // Official art: the icon sits under its frame. Both are hidden by CSS
    // below ART_MIN_SCALE and swapped per allocation state in paintNode.
    const family = frameFamily(node);
    const iconIndex = TREE_ART.nodeIcons[node.id];
    const icon = iconIndex === undefined ? null
      : spriteImage(TREE_ART.images.skillsDisabled, TREE_ART.icons[iconIndex], 'poe2-node-art poe2-node-icon');
    const frame = family ? spriteImage(TREE_ART.images.frame, TREE_ART.frames[FRAME_STATES[family][0]], 'poe2-node-art poe2-node-frame') : null;
    if (icon) group.append(icon);
    if (frame) {
      group.append(frame);
      if (frame.hasAttribute('href')) group.classList.add('has-art');
    }
    const artRadius = frame ? Number(frame.getAttribute('width')) / 2 : 0;

    const label = document.createElementNS(SVG_NS, 'text');
    label.setAttribute('y', String(-radius - 14));
    if (isRoot) label.textContent = node.name;
    group.append(label);

    nodeFragment.append(group);
    state.nodeElements.set(node.id, {
      group, label, circle, kindRing, halo: null, radius, screenRadius,
      icon, iconIndex, frame, family, artRadius, artState: 0,
    });
  }
  elements.nodeLayer.append(nodeFragment);
  state.renderedScale = null;
  applyTransform();
  updateGraphState();
  requestAnimationFrame(() => {
    fitTree();
    // Zoom onto a node of interest (e.g. a newly selected ascendancy's start
    // node inside the start ring) after the fit settles, so the fit doesn't
    // override it.
    if (focusNodeId) centerNode(focusNodeId, false);
  });
}

// Every change to the allocation goes through here so the availability derived
// from it can never outlive it.
function setAllocation(allocated) {
  state.allocated = allocated;
  state.available = null;
}

// The nodes that are a legal next allocation, as decided by the model. Computed
// once per allocation (one parse and one replay) and reused by every node, the
// details panel and selection-only updates until the allocation or model changes.
function currentAvailability() {
  if (state.available === null) state.available = state.model.availableNodeIds([...state.allocated]);
  return state.available;
}

function setAttributeIfChanged(element, name, value) {
  if (element.getAttribute(name) !== value) element.setAttribute(name, value);
}

function paintNode(id, parts, available) {
  const isRoot = state.rootIds.has(id);
  const allocated = state.allocated.has(id);
  const selected = state.selectedId === id;
  const labelText = selected || isRoot ? state.nodeById.get(id).name : '';
  parts.group.classList.toggle('is-allocated', allocated);
  parts.group.classList.toggle('is-available', available.has(id));
  parts.group.classList.toggle('is-selected', selected);
  // Art state: 0 unallocated, 1 can allocate, 2 allocated (start nodes count
  // as allocated). Hrefs change only when the state does.
  const artState = allocated || isRoot ? 2 : available.has(id) ? 1 : 0;
  if (artState !== parts.artState) {
    parts.artState = artState;
    if (parts.frame) setSprite(parts.frame, TREE_ART.images.frame, TREE_ART.frames[FRAME_STATES[parts.family][artState]]);
    if (parts.icon) {
      setSprite(parts.icon, artState === 2 ? TREE_ART.images.skills : TREE_ART.images.skillsDisabled, TREE_ART.icons[parts.iconIndex]);
    }
  }
  const mustHave = state.mustHaves.has(id);
  const considered = state.considered.has(id);
  parts.group.classList.toggle('is-must-have', mustHave);
  parts.group.classList.toggle('is-considered', considered);
  // Halos are created only for marked nodes, so the full tree carries none.
  if ((mustHave || considered) && !parts.halo) {
    const shown = shownRadius(parts, Number(parts.circle.getAttribute('r')), elements.tree.classList.contains('is-art'));
    parts.halo = document.createElementNS(SVG_NS, 'circle');
    parts.halo.setAttribute('r', String(haloRadius(shown, state.view.scale)));
    parts.group.prepend(parts.halo);
  }
  if (parts.halo && (mustHave || considered)) {
    setAttributeIfChanged(parts.halo, 'class', considered ? 'poe2-node-halo is-considered' : 'poe2-node-halo');
  } else if (parts.halo) {
    parts.halo.remove();
    parts.halo = null;
  }
  setAttributeIfChanged(parts.group, 'aria-pressed', String(allocated || isRoot));
  setAttributeIfChanged(parts.group, 'tabindex', selected || isRoot ? '0' : '-1');
  if (parts.label.textContent !== labelText) parts.label.textContent = labelText;
}

// Full refresh, for a new model or a changed allocation.
function updateGraphState() {
  if (!state.model) return;
  const available = currentAvailability();
  for (const [id, parts] of state.nodeElements) paintNode(id, parts, available);
  const active = new Set([...state.allocated, ...state.rootIds]);
  for (const edge of state.edgeElements) {
    edge.element.classList.toggle('is-allocated', active.has(edge.fromId) && active.has(edge.toId));
  }
  const totals = state.model.pointCost([...state.allocated]);
  elements.passiveTotal.textContent = String(totals.passive);
  elements.ascendancyTotal.textContent = String(totals.ascendancy);
  renderLevelEstimate(totals.passive);
  elements.resetButton.disabled = state.allocated.size === 0;
  renderNetBonuses();
  renderInventoryComparison();
  updateDetails();
  scheduleDraftSave();
}

// Selection-only refresh: the allocation is unchanged, so only the previously
// and newly selected nodes and the details panel can differ.
function updateSelectionState(previousId) {
  if (!state.model) return;
  const available = currentAvailability();
  for (const id of new Set([previousId, state.selectedId])) {
    const parts = id ? state.nodeElements.get(id) : null;
    if (parts) paintNode(id, parts, available);
  }
  updateDetails();
}

function updateDetails() {
  if (state.tooltipNodeId) renderTooltip(state.tooltipNodeId);
  const node = state.selectedId ? state.nodeById.get(state.selectedId) : null;
  elements.nodeStats.replaceChildren();
  if (!node) {
    elements.detailsTitle.textContent = 'Select a node';
    elements.nodeMeta.textContent = 'Choose any visible node to see its stats and allocation state.';
    elements.toggleNode.textContent = 'Allocate node';
    elements.toggleNode.disabled = true;
    elements.toggleMustHave.textContent = 'Mark must-have';
    elements.toggleMustHave.disabled = true;
    elements.toggleConsidered.textContent = 'Consider';
    elements.toggleConsidered.disabled = true;
    elements.compactTitle.textContent = 'Select a node';
    elements.compactToggleNode.textContent = 'Allocate';
    elements.compactToggleNode.disabled = true;
    elements.compactToggleMustHave.textContent = 'Must-have';
    elements.compactToggleMustHave.setAttribute('aria-pressed', 'false');
    elements.compactToggleMustHave.disabled = true;
    elements.compactToggleConsidered.textContent = 'Consider';
    elements.compactToggleConsidered.setAttribute('aria-pressed', 'false');
    elements.compactToggleConsidered.disabled = true;
    return;
  }

  const isRoot = state.rootIds.has(node.id);
  const isAllocated = state.allocated.has(node.id);
  const canAllocate = currentAvailability().has(node.id);
  elements.detailsTitle.textContent = node.name || `Node ${node.id}`;
  elements.nodeMeta.textContent = `${node.domain === 'ascendancy' ? 'Ascendancy' : 'Passive'} · ${node.kind} · ID ${node.id}${isRoot ? ' · implicit free start' : isAllocated ? ' · allocated' : canAllocate ? ' · available next' : ' · not currently available'}`;
  const lines = readableStatLines(node.stats);
  for (const line of lines) {
    const item = document.createElement('li');
    item.textContent = line;
    elements.nodeStats.append(item);
  }
  if (lines.length === 0) {
    const item = document.createElement('li');
    item.textContent = 'No stat text in this export.';
    elements.nodeStats.append(item);
  }
  elements.toggleNode.textContent = isRoot ? 'Starting node' : isAllocated ? 'Remove node' : 'Allocate node';
  elements.toggleNode.disabled = isRoot || !state.enabled || state.computing;
  const isMustHave = state.mustHaves.has(node.id);
  elements.toggleMustHave.textContent = isRoot ? 'Start node' : isMustHave ? 'Unmark must-have' : 'Mark must-have';
  elements.toggleMustHave.setAttribute('aria-pressed', String(isMustHave));
  elements.toggleMustHave.disabled = isRoot || !state.enabled || state.computing;
  const isConsidered = state.considered.has(node.id);
  elements.toggleConsidered.textContent = isRoot ? 'Start node' : isConsidered ? 'Remove from considered' : 'Consider';
  elements.toggleConsidered.setAttribute('aria-pressed', String(isConsidered));
  elements.toggleConsidered.disabled = isRoot || !state.enabled || state.computing;

  elements.compactTitle.textContent = node.name || `Node ${node.id}`;
  elements.compactToggleNode.textContent = isRoot ? 'Start node' : isAllocated ? 'Remove' : 'Allocate';
  elements.compactToggleNode.disabled = elements.toggleNode.disabled;
  elements.compactToggleMustHave.textContent = isMustHave ? 'Unmark' : 'Must-have';
  elements.compactToggleMustHave.setAttribute('aria-pressed', String(isMustHave));
  elements.compactToggleMustHave.disabled = elements.toggleMustHave.disabled;
  elements.compactToggleConsidered.textContent = isConsidered ? 'Unconsider' : 'Consider';
  elements.compactToggleConsidered.setAttribute('aria-pressed', String(isConsidered));
  elements.compactToggleConsidered.disabled = elements.toggleConsidered.disabled;
}

function nodeStateLabel(nodeId) {
  if (state.rootIds.has(nodeId)) return 'Starting node';
  if (state.allocated.has(nodeId)) return 'Allocated';
  return currentAvailability().has(nodeId) ? 'Available next' : 'Not yet reachable';
}

/** Fill the tooltip for `nodeId`; false (and hidden) when the node is gone. */
function renderTooltip(nodeId) {
  const node = state.model ? state.nodeById.get(nodeId) : null;
  if (!node) {
    hideTooltip();
    return false;
  }
  const title = document.createElement('p');
  title.className = 'poe2-tooltip__title';
  title.textContent = node.name || `Node ${node.id}`;

  const meta = document.createElement('p');
  meta.className = 'poe2-tooltip__meta';
  meta.textContent = [nodeKindLabel(node), nodeStateLabel(node.id),
    state.mustHaves.has(node.id) ? 'Must-have' : state.considered.has(node.id) ? 'Considered' : '']
    .filter(Boolean).join(' · ');

  const stats = document.createElement('ul');
  stats.className = 'poe2-tooltip__stats';
  for (const line of readableStatLines(node.stats)) {
    const item = document.createElement('li');
    item.textContent = line;
    stats.append(item);
  }
  if (stats.childElementCount === 0) {
    const item = document.createElement('li');
    item.className = 'poe2-tooltip__empty';
    item.textContent = 'No stat text in this export.';
    stats.append(item);
  }
  elements.tooltip.replaceChildren(title, meta, stats);
  return true;
}

/** Show the tooltip for `nodeId` beside the viewport point (clientX, clientY). */
function showTooltip(nodeId, clientX, clientY) {
  if (nodeId !== state.tooltipNodeId || elements.tooltip.hidden) {
    state.tooltipNodeId = nodeId;
    if (!renderTooltip(nodeId)) return;
    elements.tooltip.hidden = false;
  }
  // Prefer below-right of the point; flip to stay inside the tree panel.
  const panel = elements.treePanel.getBoundingClientRect();
  const width = elements.tooltip.offsetWidth;
  const height = elements.tooltip.offsetHeight;
  let left = clientX - panel.left + TOOLTIP_OFFSET;
  let top = clientY - panel.top + TOOLTIP_OFFSET;
  if (left + width > panel.width - 8) left = clientX - panel.left - TOOLTIP_OFFSET - width;
  if (top + height > panel.height - 8) top = clientY - panel.top - TOOLTIP_OFFSET - height;
  elements.tooltip.style.left = `${Math.max(8, left)}px`;
  elements.tooltip.style.top = `${Math.max(8, top)}px`;
}

function hideTooltip() {
  state.tooltipNodeId = null;
  elements.tooltip.hidden = true;
}

/**
 * @param {Event} event
 * @returns {string | null | undefined}
 */
function nodeIdFromEvent(event) {
  const group = event.target instanceof Element ? /** @type {SVGElement | null} */ (event.target.closest('[data-node-id]')) : null;
  return group ? group.dataset.nodeId : null;
}

function selectNode(nodeId, focus = false) {
  if (!state.nodeById.has(nodeId)) return;
  const previousId = state.selectedId;
  state.selectedId = nodeId;
  updateSelectionState(previousId);
  const parts = state.nodeElements.get(nodeId);
  if (focus && parts) parts.group.focus({ preventScroll: true });
}

/** @param {string} nodeId */
function activateNode(nodeId) {
  selectNode(nodeId);
  // Clicking an allocated node removes it (and anything it alone connected),
  // the same as "Remove node", so trimming a route takes one click per node.
  if (state.model && state.allocated.has(nodeId) && !state.rootIds.has(nodeId) && !state.computing) {
    tryAllocationChange();
    return;
  }
  // Any allocated tree (a found route, a loaded build or manual picks) is one
  // to connect to; with nothing allocated a click only selects.
  if (!state.model || !state.nodeById.has(nodeId) || state.allocated.size === 0
    || state.computing || state.rootIds.has(nodeId) || state.allocated.has(nodeId)) return;
  const result = currentAvailability().has(nodeId)
    ? { ok: true, nodeIds: [nodeId], reason: null }
    : findConnection(state.model, [...state.allocated], nodeId);
  if (!result.ok) {
    setStatus(result.reason || 'That node could not be connected to the allocated tree.', true);
    return;
  }
  setAllocation(new Set([...state.allocated, ...result.nodeIds]));
  updateGraphState();
  invalidateRoute();
  const connecting = result.nodeIds.length - 1;
  setStatus(connecting > 0
    ? `${nodeName(nodeId)} allocated with ${plural(connecting, 'connecting node')} added.`
    : `${nodeName(nodeId)} allocated.`);
}

function centerNode(nodeId, focus = true) {
  const node = state.nodeById.get(nodeId);
  if (!node) return;
  const { width, height } = svgSize();
  state.view.scale = Math.max(state.view.scale, 0.22);
  state.view.x = width / 2 - node.x * state.view.scale;
  state.view.y = height / 2 - node.y * state.view.scale;
  state.viewFitted = false;
  applyTransform();
  selectNode(nodeId, focus);
}

function tryAllocationChange() {
  const nodeId = state.selectedId;
  if (!state.model || !nodeId || state.rootIds.has(nodeId)) return;
  const candidate = new Set(state.allocated);
  const removing = candidate.delete(nodeId);
  if (!removing) candidate.add(nodeId);
  const validation = state.model.validateAllocation([...candidate]);
  let next = candidate;
  if (!validation.valid) {
    if (removing) {
      next = prunedAllocation(candidate);
    } else {
      // A node that is not adjacent yet is reached by the shortest legal path
      // from what is allocated (or from the starts), as a click on the tree does.
      const connection = findConnection(state.model, [...state.allocated], nodeId);
      next = connection.ok ? new Set([...state.allocated, ...connection.nodeIds]) : null;
    }
    if (!next) {
      setStatus(validation.reason || 'That allocation is not legal.', true);
      return;
    }
  }
  setAllocation(next);
  updateGraphState();
  invalidateRoute();
  const node = state.nodeById.get(nodeId);
  const name = node.name || `Node ${nodeId}`;
  const connecting = removing ? 0 : next.size - candidate.size;
  if (connecting > 0) {
    setStatus(`${name} allocated with ${plural(connecting, 'connecting node')} added.`);
    return;
  }
  const dependents = candidate.size - next.size;
  if (dependents > 0) {
    setStatus(`${name} removed, along with ${plural(dependents, 'dependent node')} no longer connected to a start.`);
  } else {
    setStatus(`${name} ${removing ? 'removed' : 'allocated'}.`);
  }
}

// The largest legal subset of `remaining`: grow a kept set from empty, adding
// one node the model currently allows at a time, until nothing more can be
// added. Returns null when the result does not validate.
function prunedAllocation(remaining) {
  const kept = new Set();
  for (;;) {
    const available = state.model.availableNodeIds([...kept]);
    let added = false;
    for (const id of remaining) {
      if (!kept.has(id) && available.has(id)) {
        kept.add(id);
        added = true;
        break;
      }
    }
    if (!added) break;
  }
  return state.model.validateAllocation([...kept]).valid ? kept : null;
}

// With `carry`, the visitor's choices survive the change of class or
// ascendancy: marks on nodes the new build still has are kept, and so is the
// largest part of the allocation that is still legal from the new start.
function rebuildModel(classId, ascendancyId, announce = true, preparedModel = null, carry = false) {
  const nextAscendancyId = ascendancyId || null;
  let nextModel;
  try {
    nextModel = preparedModel || buildAllocationModel(state.data, classId, nextAscendancyId);
  } catch (error) {
    elements.classSelect.value = state.classId || elements.classSelect.value;
    populateAscendancies(state.ascendancyId || '');
    setStatus(error instanceof Error ? error.message : 'The selected build could not be created.', true);
    return false;
  }

  const previous = carry && state.model
    ? { allocated: [...state.allocated], mustHaves: [...state.mustHaves], considered: [...state.considered], route: state.route }
    : null;
  state.model = nextModel;
  state.classId = classId;
  state.ascendancyId = nextAscendancyId;
  state.rootIds = new Set(nextModel.rootIds);
  setAllocation(new Set());
  state.mustHaves = new Set();
  state.considered = new Set();
  state.route = null;
  let dropped = 0;
  if (previous) {
    const nextIds = new Set(nextModel.nodes.map((node) => node.id));
    const kept = (ids) => ids.filter((id) => nextIds.has(id) && !state.rootIds.has(id));
    state.mustHaves = new Set(kept(previous.mustHaves));
    state.considered = new Set(kept(previous.considered));
    const allocated = kept(previous.allocated);
    const legal = nextModel.validateAllocation(allocated).valid ? new Set(allocated) : prunedAllocation(allocated);
    setAllocation(legal || new Set());
    dropped = previous.allocated.length - state.allocated.size
      + previous.mustHaves.length - state.mustHaves.size
      + previous.considered.length - state.considered.size;
    // The old route was computed for the old build; offer to update it.
    if (previous.route && state.allocated.size > 0) state.route = { ...previous.route, stale: true };
  }
  renderRouteSummary();
  setRouteStatus(state.route
    ? 'Route is out of date. Update it to use the current choices.'
    : state.mustHaves.size > 0 ? 'Must-have passives kept. Find a route for this build.'
      : 'Choose and mark must-have nodes, then find a route.');
  state.selectedId = nextModel.rootIds[0] || null;
  setEnabled(true);
  elements.retryButton.hidden = true;
  const ascendancyStart = nextAscendancyId
    ? nextModel.nodes.find((node) => node.kind === 'ascendancyStart' && nextModel.rootIds.includes(node.id))
    : null;
  buildGraph(ascendancyStart ? ascendancyStart.id : null);
  elements.treePanel.setAttribute('aria-busy', 'false');
  if (announce) {
    const className = selectedClass()?.name || classId;
    const ascendancyName = elements.ascendancySelect.selectedOptions[0]?.textContent || 'No ascendancy';
    const chosen = state.allocated.size + state.mustHaves.size + state.considered.size;
    const carried = !previous || chosen + dropped === 0 ? ''
      : dropped === 0 ? ' Your allocations and marked passives are kept.'
        : chosen === 0 ? ` ${plural(dropped, 'choice')} did not fit this build and ${dropped === 1 ? 'was' : 'were'} dropped.`
          : ` Your choices are kept, except ${plural(dropped, 'choice')} that did not fit this build.`;
    setStatus(`${className}, ${ascendancyName}: ${nextModel.nodes.length.toLocaleString()} nodes ready.${carried}`);
  }
  scheduleDraftSave();
  return true;
}

async function initialize() {
  setEnabled(false);
  elements.retryButton.hidden = true;
  elements.treePanel.setAttribute('aria-busy', 'true');
  setStatus('Loading the pinned passive-tree export…');
  renderLevelEstimate(null, 'Level estimate unavailable while the tree loads.');
  try {
    const data = await loadTree();
    if (!Array.isArray(data.classes) || data.classes.length === 0) {
      throw new Error('PoE2 passive tree: the pinned export offers no selectable classes.');
    }
    state.data = data;
    elements.version.textContent = `export ${data.version}`;
    replaceOptions(elements.classSelect, data.classes);
    populateAscendancies('');
    if (!rebuildModel(elements.classSelect.value, null, false)) {
      // rebuildModel has already reported why the default build failed. Keep
      // that message instead of announcing success, leave the controls that
      // need a model disabled, and offer both recoveries: choosing another
      // build or reloading the export.
      if (state.model) updateGraphState();
      else renderLevelEstimate(null, 'Level estimate unavailable: no build could be created.');
      elements.buildControls.disabled = false;
      elements.retryButton.hidden = false;
      elements.treePanel.setAttribute('aria-busy', 'false');
      return;
    }
    setStatus(`Export ${data.version} loaded. Choose a class or inspect the tree.`);
    // A share link in the address wins over the build left in this browser.
    if (extractBuildCode(window.location.hash) === null) restoreDraft();
    draftReady = true;
    await importFromLocation();
  } catch (error) {
    state.data = null;
    state.model = null;
    state.available = null;
    state.mustHaves = new Set();
    state.considered = new Set();
    state.route = null;
    renderRouteSummary();
    renderNetBonuses();
    setEnabled(false);
    renderLevelEstimate(null, 'Level estimate unavailable: the passive tree could not be loaded.');
    elements.retryButton.hidden = false;
    elements.treePanel.setAttribute('aria-busy', 'false');
    setStatus(error instanceof Error ? error.message : 'The passive tree could not be loaded.', true);
  } finally {
    void refreshSavedBuilds();
  }
}

elements.classSelect.addEventListener('change', () => {
  populateAscendancies('');
  rebuildModel(elements.classSelect.value, null, true, null, true);
});

elements.ascendancySelect.addEventListener('change', () => {
  rebuildModel(elements.classSelect.value, elements.ascendancySelect.value || null, true, null, true);
});

elements.savedBuildForm.addEventListener('submit', (event) => {
  event.preventDefault();
  void saveCurrentBuild(false);
});

elements.saveBuildAsNew.addEventListener('click', () => {
  void saveCurrentBuild(true);
});

// The last node search: { query, model, index } or null.
/** @type {{ query: string, model: unknown, index: number } | null} */
let lastSearch = null;

elements.searchForm.addEventListener('submit', (event) => {
  event.preventDefault();
  if (!state.model) return;
  const query = elements.searchInput.value.trim().toLocaleLowerCase();
  if (query === '') {
    setStatus('Enter a node name or ID to search.', true);
    return;
  }
  // Exact names and IDs come first, then partial matches; searching the same
  // text again steps to the next match.
  const exact = state.model.nodes.filter((node) => node.id.toLocaleLowerCase() === query || node.name.toLocaleLowerCase() === query);
  const partial = state.model.nodes.filter((node) => !exact.includes(node)
    && (node.name.toLocaleLowerCase().includes(query) || node.id.toLocaleLowerCase().includes(query)));
  const matches = [...exact, ...partial];
  if (matches.length === 0) {
    lastSearch = null;
    setStatus(`No node matched “${elements.searchInput.value.trim()}” in this build.`, true);
    return;
  }
  const repeated = lastSearch && lastSearch.query === query && lastSearch.model === state.model;
  const index = repeated ? (lastSearch.index + 1) % matches.length : 0;
  lastSearch = { query, model: state.model, index };
  const match = matches[index];
  centerNode(match.id);
  const position = matches.length > 1 ? ` (${index + 1} of ${matches.length.toLocaleString()}; press Find again for the next)` : '';
  setStatus(`Found ${match.name || `node ${match.id}`}${position}.`);
});

elements.toggleNode.addEventListener('click', tryAllocationChange);
elements.compactToggleNode.addEventListener('click', tryAllocationChange);
elements.toggleMustHave.addEventListener('click', () => {
  if (state.computing || !state.selectedId) return;
  setMustHave(state.selectedId, !state.mustHaves.has(state.selectedId));
});
elements.compactToggleMustHave.addEventListener('click', () => {
  if (state.computing || !state.selectedId) return;
  setMustHave(state.selectedId, !state.mustHaves.has(state.selectedId));
});
elements.toggleConsidered.addEventListener('click', () => {
  if (state.computing || !state.selectedId) return;
  setConsidered(state.selectedId, !state.considered.has(state.selectedId));
});
elements.compactToggleConsidered.addEventListener('click', () => {
  if (state.computing || !state.selectedId) return;
  setConsidered(state.selectedId, !state.considered.has(state.selectedId));
});
elements.clearConsidered.addEventListener('click', clearConsidered);
// Pasting a share link into a tab that already shows the planner changes only
// the hash, which reloads nothing, so import it here too.
window.addEventListener('hashchange', () => {
  if (plannerUsable()) void importFromLocation();
});
elements.copyLink.addEventListener('click', () => { void copyShare('link'); });
elements.copyCode.addEventListener('click', () => { void copyShare('code'); });
elements.exportBuildFile.addEventListener('click', () => { void exportBuildFile(); });
elements.importBuild.addEventListener('click', () => { void importShared(elements.importCode.value); });
elements.findRoute.addEventListener('click', computeRoute);
elements.clearMustHaves.addEventListener('click', clearMustHaves);
elements.clearRoute.addEventListener('click', clearRoute);
elements.fitButton.addEventListener('click', fitTree);
elements.retryButton.addEventListener('click', initialize);
elements.resetButton.addEventListener('click', () => {
  if (!state.model) return;
  const validation = state.model.validateAllocation([]);
  if (!validation.valid) {
    setStatus(validation.reason || 'The allocation could not be reset.', true);
    return;
  }
  setAllocation(new Set());
  state.route = null;
  renderRouteSummary();
  updateGraphState();
  renderMustHaves();
  setRouteStatus('Allocations reset. Mark must-have nodes to find another route.');
  setStatus('All allocated nodes reset. Starting nodes remain implicit and free.');
});

elements.zoomIn.addEventListener('click', () => {
  const { width, height } = svgSize();
  zoomAt(1.3, width / 2, height / 2);
});

elements.zoomOut.addEventListener('click', () => {
  const { width, height } = svgSize();
  zoomAt(1 / 1.3, width / 2, height / 2);
});

elements.tree.addEventListener('wheel', (event) => {
  if (!state.model || event.deltaY === 0) return;
  event.preventDefault();
  // Zooming moves the tree under the pointer; the next pointermove re-shows it.
  hideTooltip();
  const rect = elements.tree.getBoundingClientRect();
  zoomAt(event.deltaY < 0 ? 1.16 : 1 / 1.16, event.clientX - rect.left, event.clientY - rect.top);
}, { passive: false });

elements.tree.addEventListener('pointerdown', (event) => {
  if (!state.model || event.button !== 0) return;
  state.drag = {
    pointerId: event.pointerId,
    startX: event.clientX,
    startY: event.clientY,
    lastX: event.clientX,
    lastY: event.clientY,
    moved: false,
  };
  elements.tree.setPointerCapture(event.pointerId);
  elements.tree.classList.add('is-dragging');
});

elements.tree.addEventListener('pointermove', (event) => {
  if (!state.drag || state.drag.pointerId !== event.pointerId) return;
  const fromStartX = event.clientX - state.drag.startX;
  const fromStartY = event.clientY - state.drag.startY;
  if (Math.abs(fromStartX) + Math.abs(fromStartY) > 4) {
    state.drag.moved = true;
    hideTooltip();
  }
  const stepX = event.clientX - state.drag.lastX;
  const stepY = event.clientY - state.drag.lastY;
  state.view.x += stepX;
  state.view.y += stepY;
  state.drag.lastX = event.clientX;
  state.drag.lastY = event.clientY;
  if (stepX || stepY) state.viewFitted = false;
  applyTransform();
});

/** @param {PointerEvent} event */
function endDrag(event) {
  if (!state.drag || state.drag.pointerId !== event.pointerId) return;
  const endedDrag = state.drag;
  elements.tree.classList.remove('is-dragging');
  try {
    elements.tree.releasePointerCapture(event.pointerId);
  } catch {
    // Capture may already be released when the pointer is cancelled.
  }
  requestAnimationFrame(() => {
    if (state.drag === endedDrag) state.drag = null;
  });
}

elements.tree.addEventListener('pointerup', endDrag);
elements.tree.addEventListener('pointercancel', endDrag);

// Hover tooltips follow mouse and pen pointers; touch selects a node instead,
// and the details panel shows the same text.
elements.tree.addEventListener('pointermove', (event) => {
  if (!state.model || state.drag || event.pointerType === 'touch') return;
  const nodeId = nodeIdFromEvent(event);
  if (nodeId) showTooltip(nodeId, event.clientX, event.clientY);
  else if (state.tooltipNodeId) hideTooltip();
});

elements.tree.addEventListener('pointerleave', hideTooltip);

// Keyboard focus on a node shows its tooltip beside the node.
elements.tree.addEventListener('focusin', (event) => {
  const nodeId = nodeIdFromEvent(event);
  if (!state.model || !nodeId || !(event.target instanceof Element) || !event.target.matches(':focus-visible')) return;
  const rect = event.target.getBoundingClientRect();
  showTooltip(nodeId, rect.right, rect.top + rect.height / 2);
});

elements.tree.addEventListener('focusout', () => {
  if (state.tooltipNodeId && !state.drag) hideTooltip();
});

// Node selection is delegated to the tree. Panning captures the pointer on
// pointerdown, and browsers dispatch the click of a captured pointer at the
// capturing <svg> rather than at the node under it, so the click position is
// hit-tested whenever the event target is not inside a node.
elements.tree.addEventListener('click', (event) => {
  if (!state.model || state.drag?.moved) return;
  const nodeId = nodeIdFromEvent(event)
    || /** @type {SVGElement | null | undefined} */ (document.elementFromPoint(event.clientX, event.clientY)?.closest('[data-node-id]'))?.dataset.nodeId;
  if (nodeId) activateNode(nodeId);
});

elements.tree.addEventListener('keydown', (event) => {
  if (!state.model || event.ctrlKey || event.metaKey || event.altKey) return;
  if (event.target !== elements.tree && (event.key === 'Enter' || event.key === ' ')) {
    // Enter or Space on a focused node follows the same path as a click. Key
    // repeat is consumed too, so holding the key cannot toggle repeatedly.
    const nodeId = nodeIdFromEvent(event);
    if (!nodeId) return;
    event.preventDefault();
    if (!event.repeat) activateNode(nodeId);
    return;
  }
  const { width, height } = svgSize();
  if (event.key === '+' || event.key === '=') zoomAt(1.2, width / 2, height / 2);
  else if (event.key === '-' || event.key === '_') zoomAt(1 / 1.2, width / 2, height / 2);
  else if (event.key === '0') fitTree();
  else if (event.key === 'ArrowLeft') state.view.x += 48;
  else if (event.key === 'ArrowRight') state.view.x -= 48;
  else if (event.key === 'ArrowUp') state.view.y += 48;
  else if (event.key === 'ArrowDown') state.view.y -= 48;
  else return;
  event.preventDefault();
  if (event.key.startsWith('Arrow')) state.viewFitted = false;
  if (event.key !== '0') hideTooltip();
  applyTransform();
});

window.addEventListener('resize', () => {
  if (!state.model) return;
  const nextSize = svgSize();
  if (state.viewFitted || !state.viewSize) {
    fitTree();
    return;
  }
  const worldX = (state.viewSize.width / 2 - state.view.x) / state.view.scale;
  const worldY = (state.viewSize.height / 2 - state.view.y) / state.view.scale;
  refreshFitScale(nextSize.width, nextSize.height);
  state.view.x = nextSize.width / 2 - worldX * state.view.scale;
  state.view.y = nextSize.height / 2 - worldY * state.view.scale;
  state.viewSize = nextSize;
  state.viewFitted = false;
  hideTooltip();
  applyTransform();
});

elements.characterName.addEventListener('input', scheduleDraftSave);
elements.buildName.addEventListener('input', scheduleDraftSave);
// A pending write must not be lost when the page is closed or reloaded.
window.addEventListener('pagehide', writeDraft);

renderInventoryManager();
renderInventoryComparison();
initialize();
