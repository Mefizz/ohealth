const assert = require('node:assert/strict');
const { test } = require('node:test');
const fs = require('node:fs');
const path = require('node:path');

const view = fs.readFileSync(path.join(__dirname, '../../resources/views/livewire/service-request/service-request-selection.blade.php'), 'utf8');
const expression = view.match(/x-data="([\s\S]*?)"\s+x-intersect/)[1];

const first = { id: 'a', requisition: '0000-1111-2222-3333' };
const second = { id: 'b', requisition: '9999-1111-2222-3333' };

function selector(outcome = 'selectedId') {
    const calls = [];
    const wire = {
        number: '',
        options: [first, second],
        selectedId: null,
        pendingId: null,
        async search() {
            calls.push(['search', wire.number]);
            wire[outcome] = first.id;
        },
        async select(uuid) {
            calls.push(['select', uuid]);
            wire.selectedId = uuid;
            wire.number = wire.options.find(({ id }) => id === uuid).requisition;
        },
    };

    return { state: new Function('$wire', `return (${expression});`)(wire), calls, wire };
}

test('pasted number is normalized and searched without a dropdown click', async () => {
    const { state, calls } = selector();
    await state.updateNumber(' 0000111122223333\n', true);
    assert.deepEqual(calls, [['search', '0000-1111-2222-3333']]);
    assert.equal(state.isSelected, true);
    assert.equal(state.isOpen, false);
});

test('partial typing filters locally; a selected number is not searched again', async () => {
    const { state, calls } = selector();
    state.updateNumber('0000');
    assert.deepEqual(state.filteredOptions.map(({ id }) => id), ['a']);
    assert.equal(calls.length, 0);
    await state.updateNumber('0000111122223333');
    await state.search();
    assert.equal(calls.length, 1);
});

test('ambiguous or failed search preserves the number and opens choices', async () => {
    const { state, wire } = selector('unused');
    await state.updateNumber('0000-1111-2222-3333', true);
    assert.equal(wire.number, '0000-1111-2222-3333');
    assert.equal(state.isSelected, false);
    assert.equal(state.isOpen, true);
});

test('dropdown selects the UUID and another number drops the selection', async () => {
    const { state, calls, wire } = selector();
    await state.select(second);
    assert.deepEqual(calls, [['select', 'b']]);
    assert.equal(state.isSelected, true);
    state.updateNumber('');
    assert.equal(state.isSelected, false);
    assert.equal(wire.number, '');
});

test('an accepted asynchronous operation closes the choices without selecting', async () => {
    const { state } = selector('pendingId');
    await state.updateNumber('0000111122223333', true);
    assert.equal(state.isSelected, false);
    assert.equal(state.isOpen, false);
});
