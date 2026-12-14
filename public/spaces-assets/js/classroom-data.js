// Room records are supplied by PHP from SQLite, never from a browser seed.
if (!Array.isArray(window.NCNUBoot?.state?.rooms)) {
    throw new Error("Database data unavailable. Open this page through the PHP server.");
}
window.classroomData = JSON.parse(JSON.stringify(window.NCNUBoot.state.rooms));
window.floorplanData = {
    1: { name: "一樓", image: "" },
    2: { name: "二樓", image: "/spaces-assets/images/floorplans/floor2.svg" },
    3: { name: "三樓", image: "/spaces-assets/images/floorplans/floor3.svg" },
    4: { name: "四樓", image: "/spaces-assets/images/floorplans/floor4.svg" },
    5: { name: "五樓", image: "" }
};

window.spaceCanonicalId = function (id) {
    const aliases = window.NCNUBoot.state.aliases || {};
    return aliases[String(id)] || String(id);
};

window.getClassroom = function (id) {
    const canonical = window.spaceCanonicalId(id);
    return window.classroomData.find(function (room) {
        return room.id === canonical;
    });
};
