(function () {
    "use strict";

    const clone = value =>
        JSON.parse(JSON.stringify(value));

    if (!Array.isArray(window.classroomData)) {
        throw new Error("原始教室資料尚未載入。");
    }

    let database = clone(window.NCNUBoot.state);
    function read() { return clone(database); }
    function persist(state) {
        const entry = state.logs[0] || {};
        database = window.NCNUApi("save-rooms", {
            rooms: state.rooms, version: database.version,
            action: entry.action, roomId: entry.roomId,
            renames: state.renames || []
        });
    }

    function requireAdmin() {
        const auth = window.NCNUAuth;

        if (!auth || !auth.isAdmin()) {
            throw new Error("沒有管理員操作權限。");
        }

        return auth.currentUser();
    }

    function publish(rooms) {
        window.classroomData.splice(
            0,
            window.classroomData.length,
            ...clone(rooms)
        );
    }

    function list() {
        return clone(read().rooms);
    }

    function get(id) {
        id = window.spaceCanonicalId ? window.spaceCanonicalId(id) : String(id);
        return list().find(
            room => String(room.id) === String(id)
        ) || null;
    }

    function validate(input) {
        const rawId = String(input.id || "").trim();
        const id = window.spaceCanonicalId
            ? window.spaceCanonicalId(rawId)
            : rawId;
        const name = String(input.name || "").trim();
        const type = String(input.type || "").trim();
        const floor = Number(input.floor);
        const capacity = ['', '尚未提供'].includes(String(input.capacity ?? '').trim()) ? '尚未提供' : Number(input.capacity);

        if (!/^[\p{Script=Han}a-zA-Z0-9-]{1,30}$/u.test(id)) {
            throw new Error("教室編號格式不正確。");
        }

        if (!name || name.length > 100) {
            throw new Error("請輸入正確的教室名稱。");
        }

        if (!Number.isInteger(floor) ||
            ![-1, 1, 2, 3, 4, 5].includes(floor)) {
            throw new Error("樓層必須為 B1 或 1 至 5。");
        }

        if (!type || type.length > 50) {
            throw new Error("請輸入空間類型。");
        }

        if (capacity !== '尚未提供' && (!Number.isSafeInteger(capacity) || capacity <= 0)) {
            throw new Error("容納人數必須為正整數；未知時請留空。");
        }

        const equipment = Array.isArray(input.equipment)
            ? input.equipment
            : String(input.equipment || "")
                .split(/[\n,，、]+/);

        return {
            id,
            name,
            floor,
            type,
            capacity,
            equipment: equipment
                .map(item => String(item).trim())
                .filter(Boolean),
            description: String(
                input.description || ""
            ).trim(),
            ...(Object.prototype.hasOwnProperty.call(input, "bookingEnabled")
                ? {bookingEnabled: input.bookingEnabled === true}
                : {})
        };
    }

    // 資料與操作紀錄一併儲存
    function commit(action, id, change) {
        const user = requireAdmin();
        const state = read();
        state.renames = [];

        change(state.rooms, state);

        state.logs.unshift({
            action,
            roomId: id,
            operator: user.account,
            time: new Date().toISOString(),
            result: "成功"
        });

        // 儲存成功後才更新前台記憶體資料
        persist(state);

        publish(state.rooms);

        window.dispatchEvent(
            new CustomEvent("ncnu:rooms-updated")
        );
    }

    function create(input) {
        const room = validate(input);

        room.bookingEnabled = input.bookingEnabled === true;

        commit("新增空間", room.id, rooms => {
            if (rooms.some(r => String(r.id) === room.id)) {
                throw new Error("教室編號已存在。");
            }

            rooms.push({
                ...room,
                photos: [],
                panorama: "",
                hotspotId: null,
                positionVerified: false,
                position: { x: 50, y: 50 }
            });
        });

        return get(room.id);
    }

    function update(id, input) {
        id = window.spaceCanonicalId ? window.spaceCanonicalId(id) : String(id);

        const room = validate({
            ...input,
            id: input.id || id
        });

        commit("修改教室", id, (rooms, state) => {
            const index = rooms.findIndex(
                r => String(r.id) === id
            );

            if (index < 0) {
                throw new Error("找不到欲修改的教室。");
            }

            const old = rooms[index];
            const newId = String(room.id);
            if (rooms.some((item, itemIndex) =>
                itemIndex !== index && String(item.id) === newId
            )) {
                throw new Error("教室編號已被其他空間使用。");
            }

            // 避免破壞已建立的 Figma 熱區
            if (old.hotspotId &&
                Number(old.floor) !== room.floor) {
                throw new Error(
                    "此教室已綁定平面圖熱區，" +
                    "請於教室位置管理功能調整樓層。"
                );
            }

            if (room.bookingEnabled === undefined) {
                room.bookingEnabled = Boolean(old.bookingEnabled);
            }
            if (newId !== id) {
                state.renames.push({from: id, to: newId});
            }

            rooms[index] = {
                ...old,
                ...room
            };

            if (Number(old.floor) !== room.floor) {
                rooms[index].positionVerified = false;
                rooms[index].hotspotId = null;
                rooms[index].position = {
                    x: 50,
                    y: 50
                };
            }
        });

        return get(room.id);
    }

    function updatePhotos(id, value) {

        requireAdmin();

        id = String(id);

        const photos = String(value || "")
            .split(/\r?\n/)
            .map(path => path.trim())
            .filter(Boolean);

        if (photos.length > 30) {
            throw new Error("每間教室最多設定30張照片。");
        }

        photos.forEach(path => {

            const local =
                /^(?:images|spaces-assets\/images)\/[^\s<>"'\\]+$/i.test(path) &&
                !path.includes("..");

            let remote = false;

            try {
                remote = new URL(path).protocol === "https:";
            } catch {}

            if (!local && !remote) {
                throw new Error("無效照片路徑：" + path);
            }
        });

        commit("更新一般照片", id, rooms => {

            const room = rooms.find(
                item => String(item.id) === id
            );

            if (!room) {
                throw new Error("找不到教室。");
            }

            room.photos = [...new Set(photos)];
        });

        return get(id);
    }

    function remove(id) {
        id = window.spaceCanonicalId ? window.spaceCanonicalId(id) : String(id);

        commit("刪除空間", id, rooms => {
            const index = rooms.findIndex(
                r => String(r.id) === id
            );

            if (index < 0) {
                throw new Error("找不到欲刪除的教室。");
            }

            rooms.splice(index, 1);
        });
    }

    function search(filters = {}) {
        const keyword = String(
            filters.keyword || ""
        ).trim().toLowerCase();

        return list().filter(room => {
            const content = [
                room.id,
                room.name,
                room.type,
                room.description,
                ...(room.equipment || [])
            ].join(" ").toLowerCase();

            return (
                (!keyword || content.includes(keyword)) &&
                (!filters.floor ||
                    Number(room.floor) === Number(filters.floor)) &&
                (!filters.type || room.type === filters.type)
            );
        });
    }

    function logs() {
        requireAdmin();
        return clone(read().logs);
    }

        // BATCH-IMPORT-START

    function prepareImport(items, policy = "skip") {
        requireAdmin();

        if (!Array.isArray(items) || !items.length) {
            throw new Error("沒有可匯入的資料。");
        }

        if (!["skip", "overwrite"].includes(policy)) {
            throw new Error("重複資料處理方式不正確。");
        }

        const rooms = list();
        const existing = new Map(
            rooms.map(r => [String(r.id), r])
        );

        const seen = new Set();
        const errors = [];
        const rows = [];

        items.forEach((item, index) => {
            const line = item.line || index + 2;
            const rowErrors = [];

            function fail(field, reason) {
                rowErrors.push({ line, field, reason });
            }

            const rawId = String(item.id ?? "").trim();
            const id = window.spaceCanonicalId
                ? window.spaceCanonicalId(rawId)
                : rawId;
            const name = String(item.name ?? "").trim();
            const type = String(item.type ?? "").trim();
            const floor = Number(item.floor);
            const capacity = ['', '尚未提供'].includes(String(item.capacity ?? '').trim()) ? '尚未提供' : Number(item.capacity);

            if (!/^[a-zA-Z0-9-]{1,30}$/.test(id)) {
                fail("教室編號", "編號格式不正確");
            }

            if (seen.has(id)) {
                fail("教室編號", "匯入檔案內有重複編號");
            }

            seen.add(id);

            if (!name || name.length > 100) {
                fail("教室名稱", "必填且不得超過100字");
            }

            if (!Number.isInteger(floor) ||
                ![-1, 1, 2, 3, 4, 5].includes(floor)) {
                fail("所在樓層", "必須為 -1（B1）或1至5的整數");
            }

            if (!type || type.length > 50) {
                fail("空間類型", "必填且不得超過50字");
            }

            if (capacity !== '尚未提供' && (!Number.isSafeInteger(capacity) || capacity <= 0)) {
                fail("容納人數", "必須為正整數；未知時請留空");
            }

            const old = existing.get(id);

            if (old && policy === "overwrite" &&
                old.hotspotId &&
                Number(old.floor) !== floor) {
                fail("所在樓層", "已綁定熱區，不可直接變更樓層");
            }

            const hasX =
                String(item.x ?? "").trim() !== "";

            const hasY =
                String(item.y ?? "").trim() !== "";

            const x = Number(item.x);
            const y = Number(item.y);

            if (hasX !== hasY) {
                fail("平面圖座標", "X及Y必須同時填寫");
            }

            if (hasX && (!Number.isFinite(x) ||
                x < 0 || x > 100)) {
                fail("平面圖X座標", "必須介於0至100");
            }

            if (hasY && (!Number.isFinite(y) ||
                y < 0 || y > 100)) {
                fail("平面圖Y座標", "必須介於0至100");
            }

            function validPath(value) {
                const path = String(value || "").trim();

                if (!path) return true;

                if (/^https:\/\//i.test(path)) {
                    try {
                        return new URL(path).protocol === "https:";
                    } catch {
                        return false;
                    }
                }

                return /^(?:images|spaces-assets\/images)\/[^\s\\]+$/i.test(path) &&
                    !path.includes("..") &&
                    !/[<>"']/.test(path);
            }

            const photos = String(item.photos || "")
                .split(/[;\n；]+/)
                .map(v => v.trim())
                .filter(Boolean);

            const panorama =
                String(item.panorama || "").trim();

            if (photos.some(path => !validPath(path))) {
                fail("一般照片路徑", "請使用images/路徑或HTTPS網址");
            }

            if (!validPath(panorama)) {
                fail("360度全景照片路徑", "照片路徑不正確");
            }

            if (rowErrors.length) {
                errors.push(...rowErrors);
                return;
            }

            const room = {
                ...(old || {
                    photos: [],
                    panorama: "",
                    hotspotId: null,
                    positionVerified: false,
                    position: null
                }),
                ...validate({
                    id,
                    name,
                    type,
                    floor,
                    capacity,
                    equipment: item.equipment,
                    description: item.description
                })
            };

            if (old && Number(old.floor) !== floor) {
                room.position = null;
                room.positionVerified = false;
                room.hotspotId = null;
            }

            // 選填欄位空白時保留原有照片
            if (photos.length) room.photos = photos;
            if (panorama) room.panorama = panorama;

            if (hasX && hasY) {
                room.position = { x, y };

                // 匯入座標尚未經人工確認
                room.positionVerified = false;
            }

            rows.push({
                line,
                room,
                action: old
                    ? (policy === "skip" ? "skip" : "update")
                    : "create"
            });
        });

        return {
            rows,
            errors,
            total: items.length
        };
    }

    function batchImport(items, policy, filename) {
        const user = requireAdmin();

        // 確認匯入時再次驗證
        const preview = prepareImport(items, policy);

        if (preview.errors.length) {
            throw new Error("資料驗證失敗，未執行任何匯入。");
        }

        const state = read();

        const result = {
            filename: String(filename || ""),
            operator: user.account,
            time: new Date().toISOString(),
            total: preview.total,
            created: 0,
            updated: 0,
            skipped: 0,
            failed: 0
        };

        preview.rows.forEach(({ room, action }) => {
            if (action === "skip") {
                result.skipped++;
                return;
            }

            const index = state.rooms.findIndex(
                r => String(r.id) === String(room.id)
            );

            if (action === "update") {
                if (index < 0) {
                    throw new Error("資料已變更，請重新預覽。");
                }

                state.rooms[index] = room;
                result.updated++;

            } else {
                if (index >= 0) {
                    throw new Error("編號已存在，請重新預覽。");
                }

                state.rooms.push(room);
                result.created++;
            }
        });

        result.success =
            result.created + result.updated;

        state.logs.unshift({
            action: "批量匯入",
            roomId: result.filename,
            operator: result.operator,
            time: result.time,
            result:
                "新增 " + result.created +
                "、更新 " + result.updated +
                "、略過 " + result.skipped,
            details: result
        });

        // 所有資料及紀錄一次性寫入
        // 寫入失敗時不更新記憶體資料
        persist(state);

        publish(state.rooms);

        window.dispatchEvent(
            new CustomEvent("ncnu:rooms-updated")
        );

        return result;
    }

    // BATCH-IMPORT-END

        // PANORAMA-STORE-START

    function updatePanorama(id, value) {
        requireAdmin();

        id = String(id);
        value = String(value || "").trim();

        const old = get(id);

        if (!old) {
            throw new Error("找不到教室資料。");
        }

        const isData = /^data:image\/(?:jpeg|png|webp);base64,[a-zA-Z0-9+/=]+$/.test(value);

        const isLocal =
            /^images\/[^\s<>"'\\]+$/i.test(value) &&
            !value.includes("..");

        let isRemote = false;

        try {
            isRemote = new URL(value).protocol === "https:";
        } catch {}

        if (value && !isData && !isLocal && !isRemote) {
            throw new Error("照片路徑或格式不正確。");
        }

        if (isData && value.length > 1500000) {
            throw new Error("照片過大，請使用較小照片或設定照片路徑。");
        }

        const action = !value
            ? "刪除全景照片"
            : old.panorama
                ? "替換全景照片"
                : "新增全景照片";

        commit(action, id, rooms => {
            const room = rooms.find(
                r => String(r.id) === id
            );

            if (!room) {
                throw new Error("找不到教室資料。");
            }

            room.panorama = value;
        });

        return get(id);
    }

    // PANORAMA-STORE-END

        // PANORAMA-BATCH-START

    function batchPanorama(items, policy) {
        requireAdmin();

        if (!["skip", "overwrite"].includes(policy)) {
            throw new Error("處理方式錯誤。");
        }

        if (!Array.isArray(items) || !items.length) {
            throw new Error("沒有可匯入的照片。");
        }

        const seen = new Set();

        items.forEach(item => {
            const id = String(item.id);

            if (seen.has(id)) {
                throw new Error("教室配對重複。");
            }

            seen.add(id);

            if (!get(id)) {
                throw new Error("找不到對應教室。");
            }

            if (!/^data:image\/(?:jpeg|png|webp);base64,[a-zA-Z0-9+/=]+$/.test(item.value)) {
                throw new Error("照片格式錯誤。");
            }

            if (item.value.length > 1500000) {
                throw new Error("單張照片超過容量限制。");
            }
        });

        const result = {
            created: 0,
            updated: 0,
            skipped: 0
        };

        commit("批量匯入全景照片", "批量照片", rooms => {
            items.forEach(item => {
                const room = rooms.find(
                    r => String(r.id) === String(item.id)
                );

                if (!room) {
                    throw new Error("教室資料已變更。");
                }

                if (room.panorama && policy === "skip") {
                    result.skipped++;
                    return;
                }

                if (room.panorama) {
                    result.updated++;
                } else {
                    result.created++;
                }

                room.panorama = item.value;
            });
        });

        return result;
    }

    // PANORAMA-BATCH-END

    // POSITION-STORE-START

    function savePosition(id, value) {
        requireAdmin();

        id = String(id);

        const room = get(id);

        if (!room) {
            throw new Error("找不到教室資料。");
        }

        const floor = Number(room.floor);
        const plan = window.NCNUFloorplans.get(floor);

        const version = plan.custom
            ? String(plan.updatedAt)
            : "original";

        const mode = value.mode;

        if (!["custom", "remove", "restore"].includes(mode)) {
            throw new Error("定位操作不正確。");
        }

        let points = [];

        if (mode === "custom") {

            if (!plan.image) {
                throw new Error("請先建立樓層平面圖。");
            }

            if (value.version !== version) {
                throw new Error("平面圖已變更，請重新定位。");
            }

            points = value.points || [];

            if (points.length < 3 || points.length > 100) {
                throw new Error("熱區至少需要三個頂點。");
            }

            if (points.some(p =>
                !Number.isFinite(p.x) ||
                !Number.isFinite(p.y) ||
                p.x < 0 || p.x > 100 ||
                p.y < 0 || p.y > 100
            )) {
                throw new Error("熱區座標超出平面圖範圍。");
            }

            let area = 0;

            points.forEach((p, i) => {
                const q = points[(i + 1) % points.length];
                area += p.x * q.y - q.x * p.y;
            });

            if (Math.abs(area) < 0.01) {
                throw new Error("熱區面積過小。");
            }
        }

        const action = {
            custom: "儲存教室定位",
            remove: "刪除教室熱區",
            restore: "恢復原始熱區"
        }[mode];

        commit(action, id, rooms => {

            const target = rooms.find(
                r => String(r.id) === id
            );

            if (!target ||
                Number(target.floor) !== floor) {
                throw new Error("教室資料已變更。");
            }

            if (!target.originalPosition) {
                target.originalPosition = {
                    position: target.position || null,
                    verified: Boolean(target.positionVerified)
                };
            }

            if (mode === "restore") {

                delete target.positionOverride;

                target.position =
                    target.originalPosition.position;

                target.positionVerified =
                    target.originalPosition.verified;

                return;
            }

            target.positionOverride = {
                mode,
                floor,
                version,
                points
            };

            target.positionVerified = mode === "custom";

            if (mode === "custom") {

                target.position = {
                    x: points.reduce(
                        (sum, p) => sum + p.x, 0
                    ) / points.length,

                    y: points.reduce(
                        (sum, p) => sum + p.y, 0
                    ) / points.length
                };

            } else {
                target.position = null;
            }
        });

        return get(id);
    }

    // POSITION-STORE-END

window.NCNUData = { updatePhotos,
        savePosition,
batchPanorama,
        updatePanorama,
        prepareImport,
        batchImport,
        list,
        get,
        search,
        create,
        update,
        remove,
        logs
    };

    // 前台及後台載入相同資料
    publish(read().rooms);

    // 讓舊版教室詳細資訊查詢使用共用資料
    window.getClassroom = get;

})();
