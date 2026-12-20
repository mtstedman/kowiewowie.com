import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { BuildFileError, buildFileName, formatBuildFile, serializeBuildFile } from '../htdocs/assets/js/path-of-exile-2/build-file.js';
import { buildAllocationModel, normalizeTree } from '../htdocs/assets/js/path-of-exile-2/tree-data.js';

const RAW = JSON.parse(readFileSync(new URL('../database/data/poe2-passive-tree/data.json', import.meta.url), 'utf8'));
const TREE = normalizeTree(RAW);

// The planner's numeric node id for one of the game's string passive ids.
const hashOf = (gameId) => {
  const found = Object.entries(RAW.nodes).find(([, node]) => node.id === gameId);
  assert.ok(found, `the pinned export has no passive ${gameId}`);
  return found[0];
};

// Passive ids GGG's documented example build ("Titan Warrior") uses.
const MELEE = hashOf('melee17');
const STRENGTH = hashOf('strength89');
const TITAN_SMALL = hashOf('AscendancyWarrior1Small3');
const WARRIOR_START = '47175';
const TITAN_START = hashOf('AscendancyWarrior1Start');

const BUILD = Object.freeze({
  name: 'Titan Warrior',
  ascendancy_id: 'Warrior1',
  allocated_node_ids: [MELEE, STRENGTH, TITAN_SMALL],
});

const BUILD_ERROR = (pattern) => (error) => error instanceof BuildFileError && pattern.test(error.message);

test('a build is written in the documented Build shape, with passives as game ids in order', () => {
  assert.deepEqual(formatBuildFile(BUILD, TREE), {
    name: 'Titan Warrior',
    ascendancy: 'Warrior1',
    passives: ['melee17', 'strength89', 'AscendancyWarrior1Small3'],
  });
});

test('credits are written only when given', () => {
  const file = formatBuildFile({
    ...BUILD, name: '  Titan Warrior ', author: ' Ashka ', link: 'https://example.test/#build=abc', description: 'Line one\nLine two',
  }, TREE);
  assert.deepEqual(Object.keys(file), ['name', 'passives', 'author', 'link', 'description', 'ascendancy']);
  assert.equal(file.name, 'Titan Warrior');
  assert.equal(file.author, 'Ashka');
  assert.equal(file.description, 'Line one\nLine two');
  assert.deepEqual(Object.keys(formatBuildFile({ ...BUILD, author: ' ', link: '' }, TREE)), ['name', 'passives', 'ascendancy']);
});

test('a build without an ascendancy has no ascendancy field', () => {
  const file = formatBuildFile({ name: 'Levelling', ascendancy_id: null, allocated_node_ids: [MELEE] }, TREE);
  assert.deepEqual(file, { name: 'Levelling', passives: ['melee17'] });
});

test('class and ascendancy start nodes are left out, and repeated ids are written once', () => {
  const file = formatBuildFile({ ...BUILD, allocated_node_ids: [WARRIOR_START, TITAN_START, MELEE, MELEE, STRENGTH] }, TREE);
  assert.deepEqual(file.passives, ['melee17', 'strength89']);
});

test('a note or level range turns a passive into an object', () => {
  const file = formatBuildFile({
    ...BUILD,
    passive_details: {
      [STRENGTH]: { level_interval: [0, 30], additional_text: '<m>{<red>{Strength +5 is recommended}}' },
      [TITAN_SMALL]: { level_interval: 45 },
      [MELEE]: { additional_text: '  ' },
    },
  }, TREE);
  assert.deepEqual(file.passives, [
    'melee17',
    { id: 'strength89', level_interval: [0, 30], additional_text: '<m>{<red>{Strength +5 is recommended}}' },
    { id: 'AscendancyWarrior1Small3', level_interval: 45 },
  ]);
});

test('a build the game could not import is refused', () => {
  const refuses = (build, pattern) => assert.throws(() => formatBuildFile({ ...BUILD, ...build }, TREE), BUILD_ERROR(pattern));
  refuses({ name: '   ' }, /Name the build/);
  refuses({ name: 'Bad\u0007name' }, /name contains/);
  refuses({ author: 7 }, /author must be text/);
  refuses({ ascendancy_id: 'Warrior9' }, /Ascendancy Warrior9/);
  refuses({ allocated_node_ids: ['999999999'] }, /999999999 is not in this tree export/);
  const placeholder = Object.entries(RAW.nodes).find(([key, node]) => key !== 'root' && node.id === null)[0];
  refuses({ allocated_node_ids: [placeholder] }, /no game id/);
  refuses({ passive_details: { [WARRIOR_START]: { level_interval: 5 } } }, /not allocated/);
  for (const level_interval of [-1, 101, 1.5, [10], [30, 10], [0, 10, 20], '5']) {
    refuses({ passive_details: { [MELEE]: { level_interval } } }, /level range/);
  }
});

test('every passive a planner build can allocate has a unique game id', () => {
  for (const option of TREE.classes) {
    for (const ascendancy of [null, ...option.ascendancies.map((candidate) => candidate.id)]) {
      const nodeIds = buildAllocationModel(TREE, option.id, ascendancy).nodes.map((node) => node.id);
      const file = formatBuildFile({ name: 'All', ascendancy_id: ascendancy, allocated_node_ids: nodeIds }, TREE);
      assert.equal(new Set(file.passives).size, file.passives.length);
      assert.ok(file.passives.length > 1000);
    }
  }
});

test('the file is pretty-printed JSON that reads back as the same Build', () => {
  const file = formatBuildFile(BUILD, TREE);
  const text = serializeBuildFile(file);
  assert.ok(text.endsWith('}\n'));
  assert.deepEqual(JSON.parse(text), file);
});

test('file names are safe on every platform and always end in .build', () => {
  assert.equal(buildFileName('Titan Warrior'), 'Titan-Warrior.build');
  assert.equal(buildFileName('  ../Crème: "brûlée"?  '), 'Creme-brulee.build');
  assert.equal(buildFileName('???'), 'build.build');
  assert.equal(buildFileName('x'.repeat(200)).length, 66);
});
