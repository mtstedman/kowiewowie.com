// Path of Exile 2 Build Planner files. The game imports a build from a *.build file: JSON
// holding one Build object, documented by Grinding Gear Games as "Version: 1 (Experimental)"
// at https://www.pathofexile.com/developer/docs/game#buildplanner. A player uploads the file
// at pathofexile2.com/my-account/builds or drops it in the game's BuildPlanner folder.
//
// Only the passive side is written: name, credits, ascendancy and passives. Skills,
// inventory slots and weapon-set passives are left out because the planner does not model
// them.

/**
 * @typedef {number | [number, number]} LevelInterval
 * @typedef {{level_interval?: LevelInterval, additional_text?: string}} PassiveDetail
 * @typedef {{id: string, level_interval?: LevelInterval, additional_text?: string}} BuildPassive
 * @typedef {{name: string, author?: string, link?: string, description?: string, ascendancy?: string,
 *   passives: (string | BuildPassive)[]}} BuildFile
 * @typedef {{name: string, author?: string, link?: string, description?: string,
 *   ascendancy_id?: string | null, allocated_node_ids: Iterable<string>,
 *   passive_details?: Record<string, PassiveDetail>}} BuildFileInput
 * @typedef {{nodes: {id: string, kind: string}[], classes: {ascendancies: {id: string}[]}[],
 *   raw: Record<string, unknown>}} BuildFileTree
 */

// The game shows a character's level as 1-100; the documented example interval is [0, 100].
const MAX_LEVEL = 100;
// Start nodes are granted by the class and ascendancy, never allocated.
const START_KINDS = new Set(['classStart', 'ascendancyStart']);

export class BuildFileError extends Error {}

/** @param {unknown} value @param {string} label @param {boolean} [multiline] */
function text(value, label, multiline = false) {
  if (value === undefined || value === null) return '';
  if (typeof value !== 'string') throw new BuildFileError(`The build's ${label} must be text.`);
  const trimmed = value.trim();
  const control = multiline ? /[\u0000-\u0009\u000b-\u001f\u007f]/ : /[\u0000-\u001f\u007f]/;
  if (control.test(trimmed)) throw new BuildFileError(`The build's ${label} contains characters a build file cannot carry.`);
  return trimmed;
}

/** @param {unknown} value @param {string} nodeId @returns {LevelInterval} */
function levelInterval(value, nodeId) {
  const level = (/** @type {unknown} */ candidate) => Number.isInteger(candidate)
    && /** @type {number} */ (candidate) >= 0 && /** @type {number} */ (candidate) <= MAX_LEVEL;
  if (level(value)) return /** @type {number} */ (value);
  if (Array.isArray(value) && value.length === 2 && value.every(level) && value[0] <= value[1]) {
    return [value[0], value[1]];
  }
  throw new BuildFileError(`Passive ${nodeId} has a level range that is not a level or a [from, to] pair within 0-${MAX_LEVEL}.`);
}

/**
 * The Build object the game imports, for an allocation made in this planner. Passives keep
 * the order they are given in, and are named by the export's string ids (the game's
 * PassiveSkills ids), not by the numeric hashes the planner and tree URLs use.
 *
 * @param {BuildFileInput} build
 * @param {BuildFileTree} tree normalized tree data (`normalizeTree`)
 * @returns {BuildFile}
 */
export function formatBuildFile(build, tree) {
  const name = text(build.name, 'name');
  if (name === '') throw new BuildFileError('Name the build before exporting it.');

  /** @type {BuildFile} */
  const file = { name, passives: [] };
  for (const field of /** @type {const} */ (['author', 'link', 'description'])) {
    const value = text(build[field], field, field === 'description');
    if (value !== '') file[field] = value;
  }

  const ascendancy = build.ascendancy_id || null;
  if (ascendancy !== null) {
    if (!tree.classes.some((option) => option.ascendancies.some((candidate) => candidate.id === ascendancy))) {
      throw new BuildFileError(`Ascendancy ${ascendancy} is not in this tree export.`);
    }
    file.ascendancy = ascendancy;
  }

  const kinds = new Map(tree.nodes.map((node) => [node.id, node.kind]));
  const rawNodes = /** @type {Record<string, {id?: unknown}>} */ (tree.raw.nodes);
  const details = build.passive_details || {};
  const allocated = new Set(build.allocated_node_ids);
  for (const nodeId of Object.keys(details)) {
    if (!allocated.has(nodeId)) throw new BuildFileError(`Passive ${nodeId} has a note or level range but is not allocated.`);
  }

  for (const nodeId of allocated) {
    const kind = kinds.get(nodeId);
    if (kind === undefined) throw new BuildFileError(`Passive ${nodeId} is not in this tree export.`);
    if (START_KINDS.has(kind)) continue;
    const id = rawNodes[nodeId]?.id;
    if (typeof id !== 'string' || id === '') {
      throw new BuildFileError(`Passive ${nodeId} has no game id in this tree export, so the game cannot import it.`);
    }

    const detail = Object.hasOwn(details, nodeId) ? details[nodeId] : undefined;
    /** @type {BuildPassive} */
    const passive = { id };
    if (detail?.level_interval !== undefined) passive.level_interval = levelInterval(detail.level_interval, nodeId);
    const note = text(detail?.additional_text, `note on passive ${nodeId}`, true);
    if (note !== '') passive.additional_text = note;
    // The documented example writes a passive with nothing to add as its bare id.
    file.passives.push(Object.keys(passive).length === 1 ? id : passive);
  }
  return file;
}

/** @param {BuildFile} file @returns {string} the *.build file's contents */
export function serializeBuildFile(file) {
  return `${JSON.stringify(file, null, 2)}\n`;
}

/** @param {string} name the build's name @returns {string} a file name every platform accepts */
export function buildFileName(name) {
  const stem = name.normalize('NFKD').replace(/\p{M}+/gu, '').replace(/[^A-Za-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 60).replace(/-+$/, '');
  return `${stem || 'build'}.build`;
}
