document.addEventListener("DOMContentLoaded", async function () {

    const classrooms = window.classroomData;

    const floorplans = window.floorplanData;

    // FLOORPLAN-LEGACY-SYNC
    try {
        await window.NCNUFloorplans.ready;

        [1, 2, 3, 4, 5].forEach(n => {
            const item = window.NCNUFloorplans.get(n);

            floorplans[n] = {
                ...(floorplans[n] || {}),
                name: n + "F",
                image: item.image
            };
        });

    } catch (error) {
        console.error(error);
    }

    const floors = Object.keys(floorplans)
        .map(Number)
        .sort((a, b) => a - b);

    const params = new URLSearchParams(window.location.search);

    const requestedFloor = Number(params.get("floor"));

    const selectedRoom = params.get("room");

    let currentFloor = floors.includes(requestedFloor)
        ? requestedFloor
        : floors[0];

    const floorButtons =
        document.getElementById("floor-buttons");

    const floorImage =
        document.getElementById("floorplan-image");

    const floorMap =
        document.getElementById("floorplan-map");

    const schematic =
        document.getElementById("schematic-layer");

    const markers =
        document.getElementById("map-markers");

    const roomList =
        document.getElementById("floor-classrooms");

    // 建立樓層選擇按鈕
    floors.forEach(function (floor) {

        const button = document.createElement("button");

        button.type = "button";

        button.className = "floor-button";

        button.dataset.floor = floor;

        button.textContent = floor + " 樓";

        button.addEventListener("click", function () {

            currentFloor = floor;

            renderFloor();

        });

        floorButtons.appendChild(button);

    });

    // 建立示意平面圖
    function renderSchematic(rooms) {

        floorImage.hidden = true;

        floorMap.style.aspectRatio = "16 / 9";

        schematic.hidden = false;

        schematic.replaceChildren();

        const corridor = document.createElement("div");

        corridor.className = "schematic-corridor";

        corridor.textContent = "走廊（示意）";

        schematic.appendChild(corridor);

        rooms.forEach(function (room) {

            const block = document.createElement("div");

            block.className = "schematic-room";

            block.style.left =
                (room.position.x - 16) + "%";

            block.style.top =
                (room.position.y - 15) + "%";

            block.style.width = "32%";

            block.style.height = "30%";

            schematic.appendChild(block);

        });

        document.getElementById("floorplan-note")
            .textContent =
                "目前為示意平面圖，非實際建築配置。";

    }

    // 建立教室位置標記
    function createMarker(room) {

        const marker = document.createElement("a");

        marker.className = "map-marker";

        if (room.id === selectedRoom) {

            marker.classList.add("active-marker");

        }

        marker.textContent = room.id;

        marker.href = "/?page=spaces-classroom&id=" +
            encodeURIComponent(room.id);

        marker.style.left = room.position.x + "%";

        marker.style.top = room.position.y + "%";

        marker.title = room.name;

        marker.setAttribute(
            "aria-label",
            "查看 " + room.id + " " + room.name
        );

        return marker;

    }

    // 建立樓層教室列表
    function createRoomLink(room) {

        const link = document.createElement("a");

        link.className = "floor-room-link";

        link.href = "/?page=spaces-classroom&id=" +
            encodeURIComponent(room.id);

        const name = document.createElement("strong");

        name.textContent = room.id + "｜" + room.name;

        const action = document.createElement("span");

        action.textContent = "查看";

        link.append(name, action);

        return link;

    }

    // 顯示指定樓層
    function renderFloor() {

        const rooms = classrooms.filter(function (room) {

            return room.building === "管理學院" &&
                room.position &&
                Number(room.floor) === currentFloor &&
                window.NCNUFloorplans.hasOriginalHotspots(currentFloor);

        });

        const floorplan = floorplans[currentFloor];

        document.getElementById("floor-title")
            .textContent =
                floorplan.name + "平面圖";

        document.getElementById("floor-room-count")
            .textContent =
                "共 " + rooms.length + " 間教室";

        // 更新樓層按鈕狀態
        document.querySelectorAll(".floor-button")
            .forEach(function (button) {

                const active =
                    Number(button.dataset.floor) === currentFloor;

                button.classList.toggle("active", active);

                button.setAttribute(
                    "aria-pressed",
                    String(active)
                );

            });

        // 清除前一次圖片事件
        floorImage.onload = null;

        floorImage.onerror = null;

        // 載入樓層平面圖
        if (floorplan.image) {

            schematic.hidden = true;

            floorImage.hidden = false;

            floorImage.onload = function () {

                floorMap.style.aspectRatio =
                    floorImage.naturalWidth + " / " +
                    floorImage.naturalHeight;

            };

            floorImage.onerror = function () {

                renderSchematic(rooms);

            };

            floorImage.src = floorplan.image;

            document.getElementById("floorplan-note")
                .textContent =
                    "點選教室位置標記即可查看詳細資訊。";

        } else {

            floorImage.removeAttribute("src");

            renderSchematic(rooms);

        }

        // 更新教室位置標記及列表
        markers.replaceChildren();

        roomList.replaceChildren();

        rooms.forEach(function (room) {

            markers.appendChild(
                createMarker(room)
            );

            roomList.appendChild(
                createRoomLink(room)
            );

        });

        if (rooms.length === 0) {

            roomList.textContent =
                "目前此樓層尚未提供教室資料。";

        }

    }

    // 初始載入指定樓層
    renderFloor();

});
