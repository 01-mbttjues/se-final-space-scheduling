const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const clone = value => JSON.parse(JSON.stringify(value));
const seed = JSON.parse(fs.readFileSync('server/rooms.seed.json', 'utf8'));
let state = {rooms: clone(seed), logs: [], version: 1};
state.rooms[0].name = 'Persisted database name';
let rejectWrite = false;
const context = {
    console, URL, CustomEvent: class { constructor(type) { this.type = type; } },
    location: {replace() {}, reload() {}},
    addEventListener() {}, dispatchEvent() {},
    NCNUBoot: {state: clone(state), user: {account: 'admin@mail.ncnu.edu.tw', role: 'admin'}},
    NCNUApi(action, payload) {
        assert.equal(action, 'save-rooms');
        if (rejectWrite) throw new Error('Conflict');
        assert.equal(payload.version, state.version);
        state = {rooms: clone(payload.rooms), version: state.version + 1,
            logs: [{action: payload.action, operator: 'admin@mail.ncnu.edu.tw'}]};
        return clone(state);
    },
    NCNUFloorplans: {get: () => ({image: 'floor.svg', custom: false})}
};
context.window = context;
vm.createContext(context);
for (const name of ['classroom-data', 'permission', 'data-store']) {
    vm.runInContext(fs.readFileSync(`js/${name}.js`, 'utf8'), context);
}
const store = context.NCNUData;
assert.equal(context.classroomData[0].name, 'Persisted database name');
assert.notEqual(context.classroomData[0].name, seed[0].name);
const room = {id: 'TEST-UI', name: 'UI room', floor: 1, type: 'Classroom', capacity: 20, equipment: ['Projector']};
store.create(room);
assert.equal(store.get(room.id).name, room.name);
store.updatePhotos(room.id, 'images/test.jpg');
store.updatePanorama(room.id, 'https://example.com/panorama.jpg');
store.savePosition(room.id, {floor: 1, mode: 'custom', version: 'original', points: [{x:10,y:10},{x:20,y:10},{x:20,y:20}]});
assert.equal(store.get(room.id).positionOverride.mode, 'custom');
store.savePosition(room.id, {floor: 1, mode: 'restore'});
assert.equal(store.get(room.id).positionOverride, undefined);
rejectWrite = true;
assert.throws(() => store.update(room.id, {...room, name: 'Must not publish'}), /Conflict/);
assert.equal(store.get(room.id).name, room.name);
assert.equal(context.classroomData.find(r => r.id === room.id).name, room.name);
rejectWrite = false;
store.remove(room.id);
assert.equal(store.get(room.id), null);
console.log('PASS: frontend store uses server state, media, hotspots, CRUD, and preserves state on rejected writes');
