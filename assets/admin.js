/* Wabizi settings pages: add/remove webhook rule rows and campaign rows. */
(function () {
    // Order Events: extra webhook rules.
    var rules = document.getElementById('wabizi-oe-rules');
    var ruleTpl = document.getElementById('wabizi-oe-template');
    var ruleAdd = document.getElementById('wabizi-oe-add');
    if (rules && ruleTpl && ruleAdd) {
        var nextRule = parseInt(rules.getAttribute('data-next'), 10) || 0;
        ruleAdd.addEventListener('click', function () {
            rules.insertAdjacentHTML('beforeend', ruleTpl.innerHTML.split('__INDEX__').join(String(nextRule++)));
        });
        rules.addEventListener('click', function (e) {
            if (e.target.matches('.wabizi-oe-remove')) e.target.closest('.wabizi-oe-rule').remove();
        });
    }

    // Marketing Follow-ups: campaigns.
    var box = document.getElementById('wabizi-campaigns');
    var tpl = document.getElementById('wabizi-campaign-template');
    var add = document.getElementById('wabizi-campaign-add');
    if (!box || !tpl || !add) return;
    var next = parseInt(box.getAttribute('data-next'), 10) || 0;
    // Show only the fields the chosen campaign type uses.
    function sync(row) {
        if (!row) return;
        var type = row.querySelector('select').value;
        row.querySelector('.wabizi-f-days').style.display = ['winback', 'never_ordered'].indexOf(type) !== -1 ? '' : 'none';
        row.querySelector('.wabizi-f-points').style.display = type === 'points' ? '' : 'none';
        row.querySelector('.wabizi-f-phones').style.display = type === 'selected' ? '' : 'none';
    }
    add.addEventListener('click', function () {
        box.insertAdjacentHTML('beforeend', tpl.innerHTML.split('__INDEX__').join(String(next++)));
        sync(box.lastElementChild);
    });
    box.addEventListener('click', function (e) {
        if (e.target.matches('.wabizi-campaign-remove')) e.target.closest('.wabizi-campaign').remove();
    });
    box.querySelectorAll('.wabizi-campaign').forEach(sync);
    box.addEventListener('change', function (e) { if (e.target.matches('select')) sync(e.target.closest('.wabizi-campaign')); });
}());
