// ==================================================
// 已校正的教室位置
// 請依照實際平面圖設定教室座標
// x、y 為 0 至 100 的百分比
// ==================================================

window.verifiedRoomPositions = {

    // 設定格式範例：
    // "R301": { floor: 3, x: 25.5, y: 40.2 }

};

// 將已校正的座標套用至教室資料

window.classroomData.forEach(function (room) {

    const position =
        window.verifiedRoomPositions[room.id];

    if (
        position &&
        position.floor === room.floor &&
        Number.isFinite(position.x) &&
        Number.isFinite(position.y) &&
        position.x >= 0 &&
        position.x <= 100 &&
        position.y >= 0 &&
        position.y <= 100
    ) {

        room.position = {
            x: position.x,
            y: position.y
        };

        room.positionVerified = true;

    }

});
