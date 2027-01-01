document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.eventadmin-tabs').forEach(root => {
        const tabs = [...root.querySelectorAll('[role="tab"]')];
        const panels = [...root.querySelectorAll('[role="tabpanel"]')];
        function select(tab) {
            tabs.forEach(item => {
                const active = item === tab;
                item.classList.toggle('active', active);
                item.setAttribute('aria-selected', String(active));
                item.tabIndex = active ? 0 : -1;
            });
            panels.forEach(panel => { panel.hidden = panel.id !== tab.dataset.tab; });
        }
        tabs.forEach((tab, index) => {
            tab.addEventListener('click', () => select(tab));
            tab.addEventListener('keydown', event => {
                let next;
                if (event.key === 'ArrowRight') next = (index + 1) % tabs.length;
                if (event.key === 'ArrowLeft') next = (index + tabs.length - 1) % tabs.length;
                if (event.key === 'Home') next = 0;
                if (event.key === 'End') next = tabs.length - 1;
                if (next === undefined) return;
                event.preventDefault();
                select(tabs[next]);
                tabs[next].focus();
            });
        });
    });
});

jQuery(document).ready(function ($) {

    function sortShiftsByStart($container) {
        const $boxes = $container.find('.shift-box');

        $boxes.sort(function (a, b) {
            const aStart = new Date($(a).find('.shift-datetime').data('start'));
            const bStart = new Date($(b).find('.shift-datetime').data('start'));
            return aStart - bStart;
        });

        $boxes.detach().appendTo($container);
    }

    $('.eventadmin-assign-form').each(function () {
        const $form = $(this);
        const $box = $form.closest('.shift-box');
        const hoursLeft = parseInt($box.data('hours-left'), 10);
        const unassignLimit = parseInt(eventadmin_ajax.unassign_limit, 10);

        if (
            $form.find('input[name="action"]').val() === 'eventadmin_unassign_ajax' &&
            !isNaN(hoursLeft) && !isNaN(unassignLimit) && hoursLeft < unassignLimit
        ) {
            const $btn = $form.find('input[type="submit"]');
            $btn.prop('disabled', true);
            $btn.val(eventadmin_ajax.i18n.unassign_disabled);
        }
    });

    // Message element
    const $msg = $('<div class="shift-message" role="status" aria-live="polite" style="display:none;"></div>').prependTo('body');

    // Delegated, because signing up can add copies of a shift to other lists on the page.
    $(document).on('submit', '.eventadmin-assign-form', function (e) {
        e.preventDefault();

        const form = $(this);
        if (form.data('pending')) return;

        const dataArray = form.serializeArray();
        const added = form.find('input[name="action"]').val() === 'eventadmin_assign_ajax';
        dataArray.push({name: '_ajax_nonce', value: eventadmin_ajax.nonce});

        form.data('pending', true);
        form.find(':submit').prop('disabled', true);
        $.post(eventadmin_ajax.ajax_url, dataArray, function (response) {
            $msg.removeClass('success error').addClass(response.success ? 'success' : 'error')
                .html(response.data.message || eventadmin_ajax.i18n.unknown_error)
                .fadeIn().delay(2500).fadeOut();

            if (response.success) {
                // Every list on the page shows all of the volunteer's own shifts.
                const source = form.closest('.shift-box');
                const copy = source.clone();
                lists.forEach(list => list.shiftChanged(source.data('shift-id'), added, response.data, copy));
            }
        }).fail(function () {
            $msg.removeClass('success').addClass('error').text(eventadmin_ajax.i18n.unknown_error).show();
        }).always(function () {
            form.data('pending', false);
            form.find(':submit').prop('disabled', false);
        });
    });

    // Regulars can have dozens of shifts ahead: show the next few, the rest on request.
    const MY_SHIFTS_SHOWN = 3;
    // Available shifts appear in steps, so hundreds of them don't make an endless page. Filters
    // and the search always look through all of them.
    const OPEN_SHIFTS_FIRST = 10;
    const OPEN_SHIFTS_STEP = 20;

    // One shift list. A page can hold several (e.g. a column per department), each with its own
    // filters and steps.
    function createList(root) {
        const mine = root.find('.section-my-shifts');
        const open = root.find('.section-open-shifts');
        const categoryFilter = root.find('.shift-category-filter');
        const textFilter = root.find('.shift-text-filter');
        const dateFilter = root.find('.shift-date-filter');
        const allFilters = categoryFilter.add(textFilter).add(dateFilter);
        const activeFilters = { category: 'all', text: '', date: '' };
        let openShiftsShown = OPEN_SHIFTS_FIRST;
        let showAllMyShifts = false;

        // The volunteer signed up for or cancelled a shift, here or in another list.
        function shiftChanged(id, added, data, copy) {
            let box = root.find('.shift-box').filter(function () { return $(this).data('shift-id') === id; }).first();
            if (!box.length) {
                if (!added) return;
                // Not offered in this list, but it belongs under "My shifts".
                box = copy.clone().attr('data-not-offered', '1').hide();
            }
            box.fadeOut(300, function () {
                const section = box.parent();
                box.detach();
                if (section.find('.shift-box').length === 0) {
                    section.find('.no-shifts').show();
                }
                if (added || !box.attr('data-not-offered')) {
                    const target = added ? mine : open;
                    updateBox(box, added, data);
                    box.appendTo(target);
                    target.find('.no-shifts').hide();
                    sortShiftsByStart(target);
                }
                refresh();
                if (!box.prop('hidden')) box.hide().fadeIn(300);
            });
        }

        function updateBox(box, added, data) {
            box.find('.shift-open').text(data.open);
            box.find('.shift-names').text(data.names);
            box.find('input[name="action"]').val(added ? 'eventadmin_unassign_ajax' : 'eventadmin_assign_ajax');
            box.find('input[type="submit"]').prop('disabled', false)
                .val(added ? eventadmin_ajax.i18n.unassign : eventadmin_ajax.i18n.assign)
                .toggleClass('button-red', added).toggleClass('button', !added);
            box.toggleClass('is-just-added', added).toggleClass('is-just-cancelled', !added);
        }

        function labelActions() {
            root.find('.eventadmin-assign-form').each(function () {
                const button = $(this).find(':submit');
                button.attr('aria-label', button.val() + ' — ' + $(this).data('context'));
            });
        }

        function collapseMyShifts() {
            const boxes = mine.find('.shift-box');
            const rest = boxes.slice(MY_SHIFTS_SHOWN);
            const collapsible = rest.length > 1; // not worth a click for a single one
            boxes.prop('hidden', false);
            if (collapsible && !showAllMyShifts) {
                // A shift signed up for just now stays visible, so it doesn't seem to vanish.
                rest.not('.is-just-added').prop('hidden', true);
            }
            root.find('.shift-box').removeClass('is-next');
            boxes.first().addClass('is-next');
            root.find('.eventadmin-toggle-my-shifts').prop('hidden', !collapsible)
                .attr('aria-expanded', String(showAllMyShifts))
                .text(showAllMyShifts ? eventadmin_ajax.i18n.show_fewer : eventadmin_ajax.i18n.show_all_shifts.replace('%d', boxes.length));
            root.find('.eventadmin-calendar-feed').prop('hidden', !boxes.length);
        }

        function limitOpenShifts() {
            const matching = open.find('.shift-box').filter(function () { return !this.hidden; });
            let rest = matching.slice(openShiftsShown).not('.is-just-cancelled');
            if (rest.length < 3) rest = $(); // not worth a click
            rest.prop('hidden', true);
            root.find('.eventadmin-more-shifts').prop('hidden', !rest.length)
                .text(eventadmin_ajax.i18n.show_more_shifts.replace('%d', rest.length));
        }

        // "My shifts": the next one on its own, the others by month (every card shows its own
        // date). All other sections by day.
        function addHeadings() {
            root.find('.shift-section').each(function () {
                const section = $(this);
                const own = section.is(mine);
                let previous = null;
                section.find('.shift-day-heading').remove();
                section.find('.shift-box').each(function (index) {
                    if (this.hidden) return;
                    const day = this.dataset.dateLabel;
                    const label = !own ? day : index === 0 ? eventadmin_ajax.i18n.next_shift : this.dataset.monthLabel;
                    if (label !== previous) $('<h3 class="shift-day-heading">').text(label).insertBefore(this);
                    previous = label;
                });
            });
        }

        // The filters only apply to the available shifts.
        function refresh() {
            open.find('.shift-box').each(function () {
                const $box = $(this);
                const cats = $box.data('category')?.split(' ') || [];
                const startRaw = $box.find('.shift-datetime').data('start') || '';

                const catOk  = activeFilters.category === 'all' || cats.includes(activeFilters.category);
                const textOk = !activeFilters.text || $box.text().toLowerCase().includes(activeFilters.text.toLowerCase());
                const dateOk = !activeFilters.date || startRaw.slice(0, 10) === activeFilters.date; // "2026-06-16"
                const visible = catOk && textOk && dateOk;
                $box.prop('hidden', !visible).toggle(visible);
            });
            const boxes = open.find('.shift-box').toArray();
            root.find('.eventadmin-filter-empty').prop('hidden', !boxes.length || boxes.some(box => !box.hidden));
            root.find('.eventadmin-clear-shift-filters').prop('hidden', !activeFilters.text && !activeFilters.date && activeFilters.category === 'all');
            limitOpenShifts();
            collapseMyShifts();
            addHeadings();
            labelActions();
        }

        root.find('.eventadmin-toggle-my-shifts').on('click', function () {
            showAllMyShifts = !showAllMyShifts;
            refresh();
        });
        root.find('.eventadmin-more-shifts').on('click', function () {
            const firstNew = open.find('.shift-box[hidden]').first();
            openShiftsShown += OPEN_SHIFTS_STEP;
            refresh();
            // The button may be gone now; continue at the first new shift for keyboard users.
            firstNew.attr('tabindex', '-1')[0]?.focus({ preventScroll: true });
        });
        root.find('.eventadmin-find-shift').on('click', function () { open.trigger('focus'); });
        allFilters.on('input change', function () {
            activeFilters.category = categoryFilter.val() || 'all';
            activeFilters.text = (textFilter.val() || '').trim();
            activeFilters.date = dateFilter.val() || '';
            openShiftsShown = OPEN_SHIFTS_FIRST;
            refresh();
        });
        root.find('.eventadmin-clear-shift-filters').on('click', function () {
            categoryFilter.val('all');
            textFilter.add(dateFilter).val('');
            allFilters.first().trigger('change').trigger('focus');
        });

        refresh();
        return { shiftChanged };
    }

    $('.eventadmin-calendar-copy').on('click', function () {
        const button = $(this);
        const input = button.closest('details').find('input')[0];
        input.focus();
        input.select();
        const done = () => button.text(eventadmin_ajax.i18n.copied);
        if (navigator.clipboard) {
            navigator.clipboard.writeText(input.value).then(done).catch(() => {});
        } else if (document.execCommand('copy')) {
            done();
        }
    });

    const lists = $('.eventadmin-shifts').toArray().map(element => createList($(element)));
});
