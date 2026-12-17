import assert from 'node:assert/strict';
import test from 'node:test';

await import('../htdocs/assets/js/palworld-breeding-engine.js');
const { buildDataset, findRoute } = globalThis.PalworldBreeding;

function pal(internalName, paldexNo) {
    return {
        InternalName: internalName,
        Name: internalName,
        Id: { PalDexNo: paldexNo, IsVariant: false },
    };
}

function row(parent1, parent2, child) {
    return {
        Parent1InternalName: parent1,
        Parent2InternalName: parent2,
        ChildInternalName: child,
    };
}

function dataset(names, rows) {
    return buildDataset(
        { Version: 'test', Pals: names.map((name, index) => pal(name, index + 1)) },
        { Breeding: rows },
    );
}

test('rejects unknown exclusions while known exclusions constrain helpers', () => {
    const breeding = dataset(
        ['HelperA', 'HelperB', 'Target'],
        [row('HelperA', 'HelperB', 'Target')],
    );
    const request = { target: 'target', traits: [], sources: [] };

    const unknown = findRoute(breeding, { ...request, excluded: ['missing-pal'] });
    assert.equal(unknown.ok, false);
    assert.equal(unknown.reason, 'invalid-request');
    assert.match(unknown.message, /excluded pal.*missing-pal/i);

    const allowed = findRoute(breeding, request);
    assert.equal(allowed.ok, true);

    const excluded = findRoute(breeding, { ...request, excluded: ['helpera'] });
    assert.equal(excluded.ok, false);
    assert.equal(excluded.reason, 'no-route');
});

test('rejects duplicate normalized source IDs and accepts distinct IDs', () => {
    const breeding = dataset(
        ['Source', 'Target'],
        [row('Source', 'Source', 'Target')],
    );
    const source = (id, traits, gender) => ({ id, pal: 'source', traits, gender });
    const request = {
        target: 'target',
        traits: ['Swift'],
        sources: [source(7, ['Swift'], 'male'), source('7', [], 'female')],
    };

    const duplicate = findRoute(breeding, request);
    assert.equal(duplicate.ok, false);
    assert.equal(duplicate.reason, 'invalid-request');
    assert.match(duplicate.message, /source id.*7.*unique/i);

    const distinct = findRoute(breeding, {
        ...request,
        sources: [source(7, ['Swift'], 'male'), source('8', [], 'female')],
    });
    assert.equal(distinct.ok, true);
    assert.equal(distinct.stepCount, 1);
    assert.deepEqual(
        distinct.root.parents.map((parent) => parent.sourceId).sort(),
        ['7', '8'],
    );
});
