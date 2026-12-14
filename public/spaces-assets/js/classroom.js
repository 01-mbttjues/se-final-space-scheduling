document.addEventListener("DOMContentLoaded", function () {

    // 取得網址中的教室編號
    const params = new URLSearchParams(window.location.search);

    const roomId = params.get("id");

    const room = window.getClassroom(roomId);

    const content = document.getElementById("room-content");

    const notFound = document.getElementById("room-not-found");

    // 判斷教室是否存在
    if (!room) {

        notFound.hidden = false;

        return;

    }

    content.hidden = false;

    // 設定文字內容
    function setText(id, value) {

        document.getElementById(id).textContent = value;

    }

    const floorLabel = room.floor === null || room.floor === undefined
        ? "樓層未提供"
        : room.floor === -1 ? "B1" : room.floor + " 樓";
    const buildingLabel = room.building ? room.building + " " : "";

    // 顯示基本資訊
    document.title = room.name + "｜管院空間查詢網站";

    setText("room-name", room.name);

    setText(
        "room-subtitle",
        room.id + "｜" + buildingLabel + floorLabel + "｜" + room.type
    );

    setText("room-id", room.id);
    setText("room-full-name", room.name);
    setText("room-floor", buildingLabel + floorLabel);
    setText("room-type", room.type);
    setText("room-capacity", (typeof room.capacity === "number" ? room.capacity + " 人" : room.capacity));
    setText("room-description", room.description);

    // 顯示教室設備
    const equipmentList =
        document.getElementById("equipment-list");

    room.equipment.forEach(function (equipment) {

        const item = document.createElement("li");

        item.textContent = equipment;

        equipmentList.appendChild(item);

    });

    if (room.equipment.length === 0) {

        const item = document.createElement("li");

        item.textContent = "尚未提供設備資訊";

        equipmentList.appendChild(item);

    }

    // 顯示實景照片
    const gallery =
        document.getElementById("photo-gallery");

    const photoEmpty =
        document.getElementById("photo-empty");

    if (room.photos.length === 0) {

        photoEmpty.hidden = false;

    } else {

        room.photos.forEach(function (path, index) {

            const link = document.createElement("a");

            link.href = path;
            link.target = "_blank";
            link.rel = "noopener noreferrer";

            const image = document.createElement("img");

            image.src = path;

            image.alt =
                room.name + "實景照片 " + (index + 1);

            image.loading = "lazy";

            image.addEventListener("error", function () {

                link.remove();

                if (gallery.children.length === 0) {

                    photoEmpty.hidden = false;

                }

            });

            link.appendChild(image);

            gallery.appendChild(link);

        });

    }

    // 初始化360度全景照片
    const panoramaViewer =
        document.getElementById("panorama-viewer");

    const panoramaEmpty =
        document.getElementById("panorama-empty");

    function showPanoramaError(message) {

        panoramaViewer.hidden = true;

        panoramaEmpty.hidden = false;

        setText("panorama-message", message);

    }

    if (!room.panorama) {

        showPanoramaError("尚未提供360度全景照片");

    } else if (!window.pannellum) {

        showPanoramaError(
            "全景瀏覽器載入失敗，請確認網路連線"
        );

    } else {

        try {

            panoramaViewer.hidden = false;

            const viewer = pannellum.viewer(
                "panorama-viewer",
                {
                    type: "equirectangular",
                    panorama: room.panorama,
                    autoLoad: true,
                    showControls: true,
                    showZoomCtrl: true,
                    showFullscreenCtrl: true,
                    compass: false,
                    hfov: 100
                }
            );

            viewer.on("error", function () {

                showPanoramaError(
                    "360度全景照片無法載入"
                );

            });

        } catch (error) {

            console.error(error);

            showPanoramaError(
                "全景照片初始化失敗"
            );

        }

    }

    // 顯示教室所在位置
    setText(
        "location-description",
        room.locationText || (room.name + "位於" + buildingLabel + floorLabel + "。")
    );

    const floorplan = room.building === "管理學院" && room.floor !== null
        ? window.floorplanData[room.floor]
        : null;

    const locationImage =
        document.getElementById("location-image");

    const schematic =
        document.getElementById("location-schematic");

    const marker =
        document.getElementById("location-marker");

    const preview =
        document.getElementById("location-preview");

    // 建立示意平面圖
    function showSchematic() {

        locationImage.hidden = true;

        preview.style.aspectRatio = "16 / 9";

        schematic.hidden = false;

        schematic.replaceChildren();

        const corridor = document.createElement("div");

        corridor.className = "schematic-corridor";

        corridor.textContent = "走廊（示意）";

        schematic.appendChild(corridor);

        window.classroomData
            .filter(item => item.floor === room.floor && item.position &&
                (item.building || "管理學院") === (room.building || "管理學院"))
            .forEach(function (item) {

                const block = document.createElement("div");

                block.className = "schematic-room";

                block.style.left =
                    (item.position.x - 16) + "%";

                block.style.top =
                    (item.position.y - 15) + "%";

                block.style.width = "32%";
                block.style.height = "30%";

                schematic.appendChild(block);

            });

        setText(
            "location-note",
            "此為示意位置，並非實際建築平面圖。"
        );

    }

    // 載入正式平面圖或顯示示意圖
    if (room.position && floorplan && floorplan.image) {

        schematic.hidden = true;

        locationImage.hidden = false;

        locationImage.addEventListener("load", function () {

            preview.style.aspectRatio =
                locationImage.naturalWidth + " / " +
                locationImage.naturalHeight;

        });

        locationImage.addEventListener("error", showSchematic);

        locationImage.src = floorplan.image;

        setText(
            "location-note",
            "位置依據樓層平面圖熱區中心顯示。"
        );

    } else if (room.position) {

        showSchematic();

    } else {

        locationImage.hidden = true;
        schematic.hidden = true;
        setText("location-note", "尚未提供此空間的平面圖位置。");

    }

    // 設定目前教室的位置標記
    marker.textContent = room.id;

    marker.hidden = !room.position;
    marker.style.left = (room.position?.x ?? 0) + "%";

    marker.style.top = (room.position?.y ?? 0) + "%";

    if (!room.position) setText("location-note", "尚未提供此空間的平面圖位置。");
    if (!floorplan || !room.position) document.getElementById("floorplan-link").hidden = true;

    // 連結至對應樓層平面圖
    document.getElementById("floorplan-link").href =
        "/?page=spaces-floorplan&floor=" +
        encodeURIComponent(room.floor) +
        "&room=" +
        encodeURIComponent(room.id);

});
