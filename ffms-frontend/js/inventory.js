/**
 * FFMS Inventory Page — API: /inventory, /inventory/{id}, /inventory/{id}/stock-movement
 */
(function () {
    "use strict";
    var p = FFMS.page;
    var allItems  = [];
    var itemStore = {};

    // Category: a list people can add to (Other + a new name), for the form and the filter
    var catSel = document.getElementById("itemCategory");
    FFMS.lists.ready().then(function () { FFMS.lists.setup(catSel, "inventory_category", { default: "seed" }); });
    FFMS.lists.filter(document.getElementById("invCategory"), "inventory_category", "All categories");

    function loadFarms() {
        FFMS.api.get("/farms").then(function (farms) {
            p.populateSelect("itemFarmId", farms || [], "id", "name", "Select farm…");
        }).catch(function () {});
    }

    function loadInventory() {
        var parts = [];
        var search   = document.getElementById("invSearch").value.trim();
        var category = document.getElementById("invCategory").value;
        var lowOnly  = document.getElementById("lowStockOnly").checked;
        var farmId   = localStorage.getItem("ffms_farm_id") || sessionStorage.getItem("ffms_farm_id");
        if (search)   parts.push("search="   + encodeURIComponent(search));
        if (category) parts.push("category=" + encodeURIComponent(category));
        if (farmId)   parts.push("farm_id="  + encodeURIComponent(farmId));
        var endpoint = lowOnly ? "/inventory/low-stock" : "/inventory";
        var qs = parts.length ? "?" + parts.join("&") : "";

        Promise.all([FFMS.api.get(endpoint + qs), FFMS.lists.ready()]).then(function (res) {
            var items = res[0];
            allItems  = items || [];
            itemStore = {};
            allItems.forEach(function (i) { itemStore[i.id] = i; });
            var low = allItems.filter(function (i) { return parseInt(i.is_low_stock) || parseFloat(i.quantity) <= parseFloat(i.reorder_level); }).length;
            document.getElementById("sumTotal").textContent = allItems.length;
            document.getElementById("sumLow").textContent   = low;
            renderInventory(allItems);
        }).catch(function (err) {
            p.showAlert("pageAlert", err.message, "error");
            document.getElementById("invBody").innerHTML =
                "<tr><td colspan='8' class='state-empty'>Failed to load inventory.</td></tr>";
        });
    }

    function renderInventory(items) {
        var body = document.getElementById("invBody");
        if (!items.length) { body.innerHTML = "<tr><td colspan='8' class='state-empty'>No items found.</td></tr>"; return; }
        var canEdit = p.can("inventory", "update");
        body.innerHTML = items.map(function (item) {
            var isLow    = parseInt(item.is_low_stock) || parseFloat(item.quantity) <= parseFloat(item.reorder_level);
            var stockBadge = isLow ? "<span class='badge badge-red'>Low Stock</span>" : "<span class='badge badge-green'>OK</span>";
            var actions = "<td class='actions'>";
            if (p.can("inventory", "stock_movement")) {
                actions += "<button class='btn-secondary' onclick='openStockMovement(" + item.id + ")'>Move Stock</button>";
            }
            if (canEdit) {
                actions += "<button class='btn-edit' onclick='editItem(" + item.id + ")'>Edit</button>";
                if (p.can("inventory", "delete")) {
                    actions += "<button class='btn-danger' onclick='deleteItem(" + item.id + ")'>Delete</button>";
                }
            }
            actions += "</td>";
            return "<tr>" +
                "<td><strong>" + p.escHtml(item.item_name) + "</strong></td>" +
                "<td>" + p.escHtml(FFMS.lists.label("inventory_category", item.category)) + "</td>" +
                "<td>" + parseFloat(item.quantity).toLocaleString() + "</td>" +
                "<td>" + p.escHtml(item.unit) + "</td>" +
                "<td>" + parseFloat(item.reorder_level).toLocaleString() + "</td>" +
                "<td>" + p.fmtDate(item.expiry_date) + "</td>" +
                "<td>" + stockBadge + "</td>" +
                actions + "</tr>";
        }).join("");
    }

    document.getElementById("btnAddItem").addEventListener("click", function () {
        clearItemForm(); document.getElementById("itemModalTitle").textContent = "Add Inventory Item"; p.openModal("itemModal");
    });

    window.editItem = function (id) {
        var item = itemStore[id]; if (!item) return;
        document.getElementById("itemId").value       = item.id;
        document.getElementById("itemFarmId").value   = item.farm_id;
        document.getElementById("itemName").value     = item.item_name;
        FFMS.lists.set(catSel, item.category);
        document.getElementById("itemUnit").value     = item.unit;
        document.getElementById("itemQty").value      = item.quantity;
        document.getElementById("itemReorder").value  = item.reorder_level;
        document.getElementById("itemExpiry").value   = item.expiry_date || "";
        document.getElementById("itemModalTitle").textContent = "Edit Inventory Item";
        p.openModal("itemModal");
    };

    document.getElementById("itemForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var id = document.getElementById("itemId").value;
        var problem = FFMS.lists.problem(catSel);
        if (problem) { p.showAlert("pageAlert", problem, "error"); return; }
        var payload = {
            farm_id:       parseInt(document.getElementById("itemFarmId").value),
            item_name:     document.getElementById("itemName").value.trim(),
            unit:          document.getElementById("itemUnit").value.trim(),
            quantity:      parseFloat(document.getElementById("itemQty").value),
            reorder_level: parseFloat(document.getElementById("itemReorder").value),
            expiry_date:   document.getElementById("itemExpiry").value || null
        };
        Object.assign(payload, FFMS.lists.values(catSel, "category"));
        var req = id ? FFMS.api.put("/inventory/" + id, payload) : FFMS.api.post("/inventory", payload);
        req.then(function () {
            if (payload.category_other) FFMS.lists.refresh();
            p.closeModal("itemModal"); p.showAlert("pageAlert","Item saved.","success"); loadInventory();
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    });

    window.deleteItem = function (id) {
        p.confirmDelete("this inventory item", function () {
            FFMS.api.delete("/inventory/" + id).then(function () {
                p.showAlert("pageAlert","Item deleted.","success"); loadInventory();
            }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
        });
    };

    function clearItemForm() {
        ["itemId","itemFarmId","itemName","itemUnit","itemExpiry"].forEach(function (i) { document.getElementById(i).value = ""; });
        document.getElementById("itemQty").value     = "0";
        document.getElementById("itemReorder").value = "0";
        FFMS.lists.set(catSel, "seed");
    }

    window.openStockMovement = function (id) {
        var item = itemStore[id]; if (!item) return;
        document.getElementById("stockItemId").value   = id;
        document.getElementById("stockItemName").textContent = "Item: " + item.item_name + " (Current: " + parseFloat(item.quantity).toLocaleString() + " " + item.unit + ")";
        document.getElementById("stockQty").value      = "";
        document.getElementById("stockNote").value     = "";
        document.getElementById("stockDate").value     = new Date().toISOString().split("T")[0];
        document.getElementById("stockType").value     = "stock_in";
        p.openModal("stockModal");
    };

    document.getElementById("stockForm").addEventListener("submit", function (e) {
        e.preventDefault();
        var itemId = document.getElementById("stockItemId").value;
        var payload = {
            type:     document.getElementById("stockType").value,
            quantity: parseFloat(document.getElementById("stockQty").value),
            date:     document.getElementById("stockDate").value,
            note:     document.getElementById("stockNote").value.trim() || null
        };
        FFMS.api.post("/inventory/" + itemId + "/stock-movement", payload).then(function () {
            p.closeModal("stockModal"); p.showAlert("pageAlert","Stock movement recorded.","success"); loadInventory();
        }).catch(function (err) { p.showAlert("pageAlert", err.message, "error"); });
    });

    document.getElementById("invSearch").addEventListener("input", loadInventory);
    document.getElementById("invCategory").addEventListener("change", loadInventory);
    document.getElementById("lowStockOnly").addEventListener("change", loadInventory);
    document.querySelectorAll("[data-close]").forEach(function (btn) {
        btn.addEventListener("click", function () { p.closeModal(btn.getAttribute("data-close")); });
    });

    loadFarms();
    loadInventory();
})();
