// ==================================================
// SVG 樓層平面圖設定
// 保留既有教室資料及樓層資料
// ==================================================

(function () {

    window.floorplanData = window.floorplanData || {};

    // 加入三樓 SVG 平面圖
    window.floorplanData[3] = {
        ...window.floorplanData[3],
        name: "三樓",
        image: "images/floorplans/floor3.svg"
    };

    // 新增四樓 SVG 平面圖
    window.floorplanData[4] = {
        ...window.floorplanData[4],
        name: "四樓",
        image: "images/floorplans/floor4.svg"
    };

    // 目前尚未確認正式教室座標
    // 不將示範座標直接套用至新增的 SVG 圖片

    window.svgFloorplanStatus = {
        3: {
            verified: false,
            message: "三樓平面圖已加入，正式教室位置標記尚待校正。"
        },
        4: {
            verified: false,
            message: "四樓平面圖已加入，正式教室資料及位置標記尚待建置。"
        }
    };

})();
