// Room records are supplied by PHP from SQLite, never from a browser seed.
if (!Array.isArray(window.NCNUBoot?.state?.rooms)) {
    throw new Error("Database data unavailable. Open this page through the PHP server.");
}
window.classroomData = JSON.parse(JSON.stringify(window.NCNUBoot.state.rooms));
window.floorplanData = {
    1: { name: "一樓", image: "" },
    2: { name: "二樓", image: "images/floorplans/floor2.svg" },
    3: { name: "三樓", image: "images/floorplans/floor3.svg" },
    4: { name: "四樓", image: "images/floorplans/floor4.svg" },
    5: { name: "五樓", image: "" }
};

window.getClassroom = function (id) {
    return window.classroomData.find(function (room) {
        return room.id === String(id);
    });
};
