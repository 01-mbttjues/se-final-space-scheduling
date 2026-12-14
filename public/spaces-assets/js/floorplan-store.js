(function () {
    "use strict";
    const defaults = {1:"",2:"/spaces-assets/images/floorplans/floor2.svg",3:"/spaces-assets/images/floorplans/floor3.svg",4:"/spaces-assets/images/floorplans/floor4.svg",5:""};
    let cache = [];
    async function request(action, data) {
        const response = await fetch('/?page=spaces-api&action=' + encodeURIComponent(action), {
            method: data === undefined ? 'GET' : 'POST',
            headers: {'Content-Type':'application/json','X-CSRF-Token':window.NCNUBoot.csrf},
            body: data === undefined ? undefined : JSON.stringify(data)
        });
        const value = await response.json();
        if (!response.ok) throw new Error(value.error || '平面圖儲存失敗');
        return value;
    }
    const ready = request('floorplans').then(rows => { cache = rows; });
    function get(floor) {
        floor = Number(floor);
        return cache.find(row => row.floor === floor) || {floor,image:defaults[floor] || '',filename:defaults[floor] ? 'floor'+floor+'.svg' : '',custom:false,deleted:false};
    }
    async function validate(file) {
        if (!(file instanceof Blob)) {
            throw new Error("請選擇平面圖檔案。");
        }

        const allowed = [
            "image/svg+xml",
            "image/jpeg",
            "image/png",
            "image/webp"
        ];

        if (!allowed.includes(file.type)) {
            throw new Error("不支援的圖片格式。");
        }

        if (file.size > 20 * 1024 * 1024) {
            throw new Error("單張平面圖不得超過20MB。");
        }

        const url = URL.createObjectURL(file);

        try {
            const img = new Image();

            await new Promise((resolve, reject) => {
                img.onload = resolve;
                img.onerror = () => reject(
                    new Error("無法讀取平面圖。")
                );
                img.src = url;
            });

            if (!img.naturalWidth ||
                !img.naturalHeight) {
                throw new Error("圖片尺寸不正確。");
            }
        } finally {
            URL.revokeObjectURL(url);
        }

        return true;
    }


    async function commit(items) {
        await ready;
        const payload = [];
        for (const item of items) {
            let image = '';
            if (item.action === 'save') {
                await validate(item.file);
                image = await new Promise((resolve,reject) => {
                    const reader = new FileReader();
                    reader.onload = () => resolve(reader.result);
                    reader.onerror = () => reject(reader.error);
                    reader.readAsDataURL(item.file);
                });
            }
            payload.push({floor:Number(item.floor),action:item.action,image,filename:item.file?.name || ''});
        }
        cache = await request('save-floorplans',{items:payload});
        window.dispatchEvent(new CustomEvent('ncnu:floorplans-updated'));
    }
    window.NCNUFloorplans = {
        ready,get,validate,commit,list:()=>[1,2,3,4,5].map(get),
        logs:()=>request('floorplan-logs'),
        hasOriginalHotspots:floor=>!get(floor).custom && [2,3,4].includes(Number(floor))
    };
})();
