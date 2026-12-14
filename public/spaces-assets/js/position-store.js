(function () {
    "use strict";

    const NS = "http://www.w3.org/2000/svg";

    function version(floor) {
        const plan = window.NCNUFloorplans.get(floor);

        return plan.custom
            ? String(plan.updatedAt)
            : "original";
    }

    function validOverride(room) {
        const value = room.positionOverride;

        return value &&
            Number(value.floor) === Number(room.floor) &&
            value.version === version(room.floor);
    }

    function originalRegion(room) {

        const floor = Number(room.floor);

        if (!window.NCNUFloorplans.hasOriginalHotspots(floor)) {
            return null;
        }

        const data =
            (window.NCNU_ROOM_HOTSPOTS || {})[floor];

        if (!data) return null;

        const map = window.NCNU_ROOM_MAP || {};

        return data.regions.find(region =>
            region.id === room.hotspotId ||
            window.spaceCanonicalId(String(map[region.id])) === String(room.id)
        ) || null;
    }

    function getRegions(floor) {

        floor = Number(floor);

        const plan = window.NCNUFloorplans.get(floor);

        if (!plan.image) return null;

        const original =
            window.NCNUFloorplans.hasOriginalHotspots(floor)
                ? (window.NCNU_ROOM_HOTSPOTS || {})[floor]
                : null;

        const viewBox = original
            ? original.viewBox
            : "0 0 100 100";

        const [vx, vy, vw, vh] =
            String(viewBox).trim()
                .split(/[\s,]+/).map(Number);

        const rooms = window.NCNUData.list().filter(
            room => Number(room.floor) === floor
        );

        const regions = [];

        window.NCNU_ROOM_MAP =
            window.NCNU_ROOM_MAP || {};

        rooms.forEach(room => {

            const override = room.positionOverride;

            if (override) {

                if (!validOverride(room)) return;
                if (override.mode === "remove") return;

                if (override.mode === "custom") {

                    const id = "CUSTOM-" + room.id;

                    const d = override.points.map((p, i) =>
                        (i ? "L" : "M") +
                        (vx + p.x * vw / 100) + " " +
                        (vy + p.y * vh / 100)
                    ).join(" ") + " Z";

                    window.NCNU_ROOM_MAP[id] = room.id;

                    regions.push({
                        id,
                        d,
                        roomId: room.id
                    });

                    return;
                }
            }

            const region = originalRegion(room);

            if (region) {
                regions.push({
                    ...region,
                    roomId: room.id
                });
            }
        });

        return { viewBox, regions };
    }

    function status(room) {

        if (room.positionOverride?.mode === "remove" &&
            Number(room.positionOverride.floor) ===
                Number(room.floor)) {

            return "已刪除熱區";
        }

        if (room.positionOverride) {

            if (!validOverride(room)) {
                return "待重新定位";
            }

            if (room.positionOverride.mode === "custom") {
                return "已自訂定位";
            }
        }

        return originalRegion(room)
            ? "原始熱區"
            : "尚未定位";
    }
    function polygonPath(points) {
        if (!points.length) return "";

        return points.map((p, i) =>
            (i ? "L" : "M") + p.x + " " + p.y
        ).join(" ") + " Z";
    }

    window.NCNUPosition = {
        version,
        validOverride,
        originalRegion,
        getRegions,
        status,
        polygonPath
    };

})();
