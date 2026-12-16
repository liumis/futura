<x-filament-panels::page>
    <div class="space-y-4">
        <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-900">
            <div class="grid gap-4 sm:grid-cols-2 max-w-3xl">
                <div>
                    <label for="absence-calendar-employee" class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-200">
                        Employee
                    </label>
                    <select
                        id="absence-calendar-employee"
                        wire:model.live="employeeId"
                        class="fi-select-input block w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-800 dark:text-white"
                    >
                        @foreach ($this->getEmployeeOptions() as $id => $name)
                            <option value="{{ $id }}">{{ $name }}</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label for="absence-calendar-status" class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-200">
                        Status
                    </label>
                    <select
                        id="absence-calendar-status"
                        wire:model.live="status"
                        class="fi-select-input block w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-800 dark:text-white"
                    >
                        @foreach ($this->getStatusOptions() as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
        </div>

        @php
            $summary = $periodSummary;
            $formatDays = static function (float|int|null $days): string {
                if ($days === null) {
                    return '—';
                }
                $rounded = round((float) $days, 2);
                $text = abs($rounded - round($rounded)) < 0.001
                    ? (string) (int) round($rounded)
                    : rtrim(rtrim(number_format($rounded, 2, '.', ''), '0'), '.');

                return $text.' d.';
            };
            $formatHours = static function (float|int|null $hours): string {
                if ($hours === null) {
                    return '—';
                }
                $rounded = round((float) $hours, 2);
                $text = abs($rounded - round($rounded)) < 0.001
                    ? (string) (int) round($rounded)
                    : rtrim(rtrim(number_format($rounded, 2, '.', ''), '0'), '.');

                return $text.' h';
            };
        @endphp
        @if (is_array($summary) && filled($employeeId))
            <div
                wire:key="absence-period-summary-{{ $employeeId }}-{{ $summary['period_label'] ?? '' }}-{{ $status ?? 'all' }}"
                class="ss-calendar-summary rounded-xl border border-gray-200 bg-white px-4 py-3 shadow-sm dark:border-gray-700 dark:bg-gray-900"
            >
                <div class="mb-2 flex flex-wrap items-baseline justify-between gap-2">
                    <p class="text-sm font-semibold text-gray-900 dark:text-gray-100">
                        Period summary
                        <span class="font-normal text-gray-500 dark:text-gray-400">· {{ $summary['period_label'] ?? '' }}</span>
                    </p>
                    <p class="text-xs text-gray-500 dark:text-gray-400">Visible employee + status filter</p>
                </div>
                <dl class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-7">
                    <div class="ss-calendar-summary__stat">
                        <dt>Worked</dt>
                        <dd>{{ $formatDays($summary['worked_days'] ?? 0) }} / {{ $formatHours($summary['worked_hours'] ?? 0) }}</dd>
                    </div>
                    <div class="ss-calendar-summary__stat">
                        <dt>Annual leave</dt>
                        <dd>{{ $formatDays($summary['annual_leave_days'] ?? 0) }}</dd>
                    </div>
                    <div class="ss-calendar-summary__stat">
                        <dt>Sick leave</dt>
                        <dd>{{ $formatDays($summary['sick_leave_days'] ?? 0) }}</dd>
                    </div>
                    <div class="ss-calendar-summary__stat">
                        <dt>Business trips</dt>
                        <dd>{{ $formatDays($summary['business_trip_days'] ?? 0) }}</dd>
                    </div>
                    <div class="ss-calendar-summary__stat">
                        <dt>Parent days used</dt>
                        <dd>{{ $formatDays($summary['parental_used_days'] ?? 0) }}</dd>
                    </div>
                    <div class="ss-calendar-summary__stat">
                        <dt>Leave balance</dt>
                        <dd>{{ $formatDays($summary['accrued_leave_available'] ?? null) }}</dd>
                    </div>
                    <div class="ss-calendar-summary__stat">
                        <dt>Parent days left</dt>
                        <dd>{{ $formatDays($summary['parental_leave_available'] ?? null) }}</dd>
                    </div>
                </dl>
            </div>
        @endif

        <div
            wire:key="absence-calendar-{{ $employeeId }}-{{ $status ?? 'all' }}-{{ $calendarVersion }}"
            x-data="absenceCalendarComponent(@js($this->calendarInitialDate()), @js($calendarView))"
            x-init="initCalendar()"
            class="space-y-4"
        >
            <script type="application/json" x-ref="calendarPayload">@json($this->getCalendarPayload())</script>

            <script>
                function absenceCalendarComponent(initialDate, initialView) {
                    return {
                        initialized: false,
                        calendar: null,
                        payload: {},
                        tooltipEl: null,
                        initialDate: initialDate || null,
                        initialView: initialView || 'dayGridMonth',
                        syncingFromCalendar: false,
                        monthKey(date) {
                            const year = date.getFullYear();
                            const month = String(date.getMonth() + 1).padStart(2, '0');

                            return year + '-' + month;
                        },
                        syncUrlFromCalendar(info) {
                            if (! info?.view || this.syncingFromCalendar) {
                                return;
                            }

                            const month = this.monthKey(info.view.currentStart);
                            const view = info.view.type || 'dayGridMonth';
                            const wire = this.$wire;
                            if (! wire) {
                                return;
                            }

                            if (wire.calendarMonth === month && wire.calendarView === view) {
                                return;
                            }

                            this.syncingFromCalendar = true;
                            wire.syncCalendarUrl(month, view).finally(() => {
                                this.syncingFromCalendar = false;
                            });
                        },
                        bindUrlWatchers() {
                            if (this._urlWatchersBound || ! this.$wire) {
                                return;
                            }

                            this._urlWatchersBound = true;
                            this.$wire.$watch('calendarMonth', (month) => {
                                if (this.syncingFromCalendar || ! this.calendar || ! month) {
                                    return;
                                }

                                const current = this.monthKey(this.calendar.view.currentStart);
                                if (current !== month) {
                                    this.calendar.gotoDate(month + '-01');
                                }
                            });
                            this.$wire.$watch('calendarView', (view) => {
                                if (this.syncingFromCalendar || ! this.calendar || ! view) {
                                    return;
                                }

                                if (this.calendar.view.type !== view) {
                                    this.calendar.changeView(view);
                                }
                            });
                        },
                        destroy() {
                            this.hideTooltip();
                            if (this.tooltipEl) {
                                this.tooltipEl.remove();
                                this.tooltipEl = null;
                            }
                            if (this.calendar) {
                                this.calendar.destroy();
                                this.calendar = null;
                            }
                            this.initialized = false;
                        },
                        escapeHtml(value) {
                            return (value ?? '')
                                .toString()
                                .replace(/&/g, '&amp;')
                                .replace(/</g, '&lt;')
                                .replace(/>/g, '&gt;')
                                .replace(/"/g, '&quot;')
                                .split(String.fromCharCode(39))
                                .join('&#039;');
                        },
                        ensureTooltip() {
                            if (this.tooltipEl) {
                                return this.tooltipEl;
                            }

                            const el = document.createElement('div');
                            el.className = 'absence-calendar-tooltip';
                            el.style.position = 'fixed';
                            el.style.zIndex = '9999';
                            el.style.display = 'none';
                            document.body.appendChild(el);
                            this.tooltipEl = el;

                            return el;
                        },
                        showTooltip(event, title, description) {
                            const el = this.ensureTooltip();
                            const safeTitle = this.escapeHtml(title);
                            const safeDescription = this.escapeHtml(description);
                            const descriptionHtml = safeDescription !== ''
                                ? '<div class="absence-calendar-tooltip__description">' + safeDescription + '</div>'
                                : '';

                            el.innerHTML = '<div class="absence-calendar-tooltip__title">' + safeTitle + '</div>' + descriptionHtml;
                            el.style.display = 'block';
                            this.moveTooltip(event);
                        },
                        moveTooltip(event) {
                            if (! this.tooltipEl || this.tooltipEl.style.display === 'none') {
                                return;
                            }

                            const offset = 14;
                            const maxLeft = window.innerWidth - this.tooltipEl.offsetWidth - 8;
                            const maxTop = window.innerHeight - this.tooltipEl.offsetHeight - 8;
                            const left = Math.min(event.clientX + offset, Math.max(8, maxLeft));
                            const top = Math.min(event.clientY + offset, Math.max(8, maxTop));

                            this.tooltipEl.style.left = left + 'px';
                            this.tooltipEl.style.top = top + 'px';
                        },
                        hideTooltip() {
                            if (! this.tooltipEl) {
                                return;
                            }

                            this.tooltipEl.style.display = 'none';
                        },
                        formatHours(value) {
                            const number = Number(value);
                            if (! Number.isFinite(number)) {
                                return '0';
                            }

                            return number.toFixed(2).replace(/\.00$/, '').replace(/(\.\d)0$/, '$1');
                        },
                        localDateKey(date) {
                            const year = date.getFullYear();
                            const month = String(date.getMonth() + 1).padStart(2, '0');
                            const day = String(date.getDate()).padStart(2, '0');

                            return year + '-' + month + '-' + day;
                        },
                        absenceCovering(dateKey) {
                            const events = this.payload.leaveEvents ?? [];

                            for (let index = 0; index < events.length; index++) {
                                const event = events[index];
                                const start = (event.start || '').slice(0, 10);
                                if (start === '') {
                                    continue;
                                }

                                const end = (event.end || '').slice(0, 10);
                                if (end !== '' && dateKey >= start && dateKey < end) {
                                    return event;
                                }

                                if (end === '' && dateKey === start) {
                                    return event;
                                }
                            }

                            return null;
                        },
                        markAbsenceDay(dayEl, dateKey) {
                            const event = this.absenceCovering(dateKey);
                            if (! event) {
                                dayEl.classList.remove('absence-calendar-day--away');
                                dayEl.style.removeProperty('--absence-color');
                                return;
                            }

                            dayEl.classList.add('absence-calendar-day--away');
                            dayEl.style.setProperty('--absence-color', event.backgroundColor || event.color || '#3b82f6');
                        },
                        buildWorkHoursHtml(workDay) {
                            if (workDay.is_not_working_day && Number(workDay.hours) === 0 && Number(workDay.actual_hours) === 0) {
                                return '<div class="absence-calendar-hours__row absence-calendar-hours__row--off">'
                                    + '<span>Off day</span>'
                                    + '<button type="button" class="absence-calendar-hours__edit" data-edit-hours>Edit</button>'
                                    + '</div>';
                            }

                            return '<div class="absence-calendar-hours__row">'
                                + '<span class="absence-calendar-hours__label">Plan</span>'
                                + '<span class="absence-calendar-hours__planned">' + this.formatHours(workDay.hours) + ' h</span>'
                                + '</div>'
                                + '<div class="absence-calendar-hours__row">'
                                + '<span class="absence-calendar-hours__label">Act</span>'
                                + '<a href="#" class="absence-calendar-hours__actual absence-calendar-hours__actual-link" data-edit-hours>'
                                + this.formatHours(workDay.actual_hours) + ' h'
                                + '</a>'
                                + '</div>'
                                + '<div class="absence-calendar-hours__row absence-calendar-hours__row--actions">'
                                + '<button type="button" class="absence-calendar-hours__edit" data-edit-hours>Edit actuals</button>'
                                + '</div>';
                        },
                        openHoursEditor(dateKey) {
                            if (! dateKey) {
                                return;
                            }

                            this.hideTooltip();

                            const wire = this.$wire;
                            if (! wire) {
                                window.alert('Could not open hours editor. Please refresh the page.');
                                return;
                            }

                            if (typeof wire.openWorkDayHoursEditor === 'function') {
                                wire.openWorkDayHoursEditor(dateKey);
                                return;
                            }

                            if (typeof wire.mountAction === 'function') {
                                wire.mountAction('editWorkDayHours', { date: dateKey });
                                return;
                            }

                            window.alert('Could not open hours editor. Please refresh the page.');
                        },
                        openAddRequest(dateKey) {
                            if (! dateKey) {
                                return;
                            }

                            this.hideTooltip();

                            const wire = this.$wire;
                            if (! wire) {
                                window.alert('Could not open add request. Please refresh the page.');
                                return;
                            }

                            if (typeof wire.openAddDayRequest === 'function') {
                                wire.openAddDayRequest(dateKey);
                                return;
                            }

                            if (typeof wire.mountAction === 'function') {
                                wire.mountAction('addDayRequest', { date: dateKey });
                                return;
                            }

                            window.alert('Could not open add request. Please refresh the page.');
                        },
                        renderWorkHours(info) {
                            const frame = info.el.querySelector('.fc-daygrid-day-frame');
                            if (! frame) {
                                return;
                            }

                            frame.querySelectorAll('.absence-calendar-hours').forEach((node) => node.remove());
                            frame.querySelectorAll('.absence-calendar-add').forEach((node) => node.remove());

                            const dateKey = info.el.getAttribute('data-date') ?? this.localDateKey(info.date);
                            const workDay = this.payload.workDays?.[dateKey];

                            this.markAbsenceDay(info.el, dateKey);

                            info.el.classList.add('absence-calendar-day--addable');
                            info.el.title = 'Click empty area to add leave, trip, or overtime';

                            const addBtn = document.createElement('button');
                            addBtn.type = 'button';
                            addBtn.className = 'absence-calendar-add';
                            addBtn.title = 'Add leave / trip / overtime';
                            addBtn.setAttribute('aria-label', 'Add leave, business trip, or overtime');
                            addBtn.innerHTML = '<span aria-hidden="true">+</span>';
                            addBtn.addEventListener('click', (event) => {
                                event.preventDefault();
                                event.stopPropagation();
                                this.openAddRequest(dateKey);
                            });

                            const dayTop = frame.querySelector('.fc-daygrid-day-top');
                            if (dayTop) {
                                dayTop.appendChild(addBtn);
                            } else {
                                frame.prepend(addBtn);
                            }

                            if (! workDay) {
                                info.el.classList.remove('absence-calendar-day--editable');

                                const spacer = document.createElement('div');
                                spacer.className = 'absence-calendar-hours absence-calendar-hours--spacer';
                                spacer.setAttribute('aria-hidden', 'true');

                                if (dayTop) {
                                    dayTop.insertAdjacentElement('afterend', spacer);
                                } else {
                                    addBtn.insertAdjacentElement('afterend', spacer);
                                }

                                return;
                            }

                            info.el.classList.add('absence-calendar-day--editable');

                            const hoursEl = document.createElement('div');
                            hoursEl.className = 'absence-calendar-hours';
                            hoursEl.title = 'Click to edit plan and actual hours';

                            if (Math.abs(Number(workDay.hours) - Number(workDay.actual_hours)) > 0.001) {
                                hoursEl.classList.add('absence-calendar-hours--variance');
                            }

                            hoursEl.innerHTML = this.buildWorkHoursHtml(workDay);

                            const openEditor = (event) => {
                                event.preventDefault();
                                event.stopPropagation();
                                this.openHoursEditor(dateKey);
                            };

                            hoursEl.addEventListener('click', openEditor);
                            hoursEl.querySelectorAll('[data-edit-hours]').forEach((node) => {
                                node.addEventListener('click', openEditor);
                            });

                            if (dayTop) {
                                dayTop.insertAdjacentElement('afterend', hoursEl);
                            } else {
                                addBtn.insertAdjacentElement('afterend', hoursEl);
                            }
                        },
                        refreshAllWorkHourBadges() {
                            if (! this.calendar) {
                                return;
                            }

                            this.calendar.el.querySelectorAll('.fc-daygrid-day').forEach((dayEl) => {
                                const dateStr = dayEl.getAttribute('data-date');
                                if (! dateStr) {
                                    return;
                                }

                                const parts = dateStr.split('-');
                                const date = new Date(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2]));

                                this.renderWorkHours({ el: dayEl, date });
                            });
                        },
                        initCalendar() {
                            if (typeof FullCalendar === 'undefined') {
                                setTimeout(() => this.initCalendar(), 100);
                                return;
                            }

                            const mount = this.$refs.calendar;
                            if (! mount) {
                                setTimeout(() => this.initCalendar(), 50);
                                return;
                            }

                            // Modal open/close can morph Livewire DOM and wipe FullCalendar
                            // while Alpine still thinks it is initialized — rebuild if empty.
                            if (this.initialized && this.calendar && mount.querySelector('.fc')) {
                                return;
                            }

                            if (this.calendar) {
                                this.calendar.destroy();
                                this.calendar = null;
                            }

                            const rawPayload = this.$refs.calendarPayload?.textContent ?? '{}';
                            this.payload = JSON.parse(rawPayload);

                            this.calendar = new FullCalendar.Calendar(mount, {
                                firstDay: 1,
                                initialView: this.initialView || 'dayGridMonth',
                                initialDate: this.initialDate || undefined,
                                height: 'auto',
                                headerToolbar: {
                                    left: 'prev,next today',
                                    center: 'title',
                                    right: 'dayGridMonth,timeGridWeek,timeGridDay',
                                },
                                events: this.payload.leaveEvents ?? [],
                                eventTimeFormat: {
                                    hour: '2-digit',
                                    minute: '2-digit',
                                    hour12: false,
                                },
                                dateClick: (info) => {
                                    const dateKey = info.dateStr || this.localDateKey(info.date);
                                    // Hours block stops propagation; empty cell / date opens add-request.
                                    this.openAddRequest(dateKey);
                                },
                                dayCellDidMount: (info) => {
                                    this.renderWorkHours(info);
                                },
                                datesSet: (info) => {
                                    requestAnimationFrame(() => this.refreshAllWorkHourBadges());
                                    this.syncUrlFromCalendar(info);
                                },
                                eventContent: (arg) => {
                                    const wrap = document.createElement('div');
                                    wrap.className = 'fc-custom-event';

                                    const title = document.createElement('div');
                                    title.className = 'fc-custom-event__title';
                                    title.textContent = arg.event.title ?? '';
                                    wrap.appendChild(title);

                                    return { domNodes: [wrap] };
                                },
                                eventDidMount: (info) => {
                                    const eventTitle = info.event.title ?? '';
                                    const tooltipText = (info.event.extendedProps.comment ?? '').trim();

                                    const onMouseEnter = (event) => this.showTooltip(event, eventTitle, tooltipText);
                                    const onMouseMove = (event) => this.moveTooltip(event);
                                    const onMouseLeave = () => this.hideTooltip();

                                    info.el.addEventListener('mouseenter', onMouseEnter);
                                    info.el.addEventListener('mousemove', onMouseMove);
                                    info.el.addEventListener('mouseleave', onMouseLeave);

                                    info.event.setExtendedProp('_tooltipHandlers', {
                                        onMouseEnter,
                                        onMouseMove,
                                        onMouseLeave,
                                    });

                                    const color = info.event.backgroundColor || info.event.borderColor;
                                    if (color) {
                                        info.el.style.backgroundColor = color;
                                        info.el.style.borderColor = color;
                                    }
                                },
                                eventWillUnmount: (info) => {
                                    const handlers = info.event.extendedProps._tooltipHandlers;
                                    if (! handlers) {
                                        return;
                                    }

                                    info.el.removeEventListener('mouseenter', handlers.onMouseEnter);
                                    info.el.removeEventListener('mousemove', handlers.onMouseMove);
                                    info.el.removeEventListener('mouseleave', handlers.onMouseLeave);
                                },
                            });

                            this.calendar.render();
                            this.initialized = true;
                            this.bindUrlWatchers();

                            if (! this._calendarMorphHooked && window.Livewire) {
                                this._calendarMorphHooked = true;
                                Livewire.hook('morph.updated', () => {
                                    queueMicrotask(() => this.initCalendar());
                                });
                            }
                        },
                    };
                }
            </script>

            <div
                wire:ignore
                class="rounded-xl border border-gray-200 bg-white p-3 shadow-sm dark:border-gray-700 dark:bg-gray-900"
            >
                <div x-ref="calendar" class="absence-calendar-mount"></div>
            </div>

            <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-900">
                <h3 class="text-base font-semibold text-gray-950 dark:text-white">
                    Calculate annual leave
                </h3>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                    Base {{ \App\Services\AnnualLeaveCalculator::DAYS_PER_YEAR }} working days/year from the earliest non-draft contract start,
                    plus seniority (DK): +{{ \App\Services\AnnualLeaveCalculator::SENIORITY_BASE_EXTRA_DAYS }} days after
                    {{ \App\Services\AnnualLeaveCalculator::SENIORITY_THRESHOLD_YEARS }} years continuous service,
                    then +{{ \App\Services\AnnualLeaveCalculator::SENIORITY_STEP_EXTRA_DAYS }} day each further
                    {{ \App\Services\AnnualLeaveCalculator::SENIORITY_STEP_YEARS }} years.
                    Minus confirmed / cancellation-pending
                    {{ \App\Services\AnnualLeaveCalculator::ANNUAL_LEAVE_TYPE_NAME }} working days up to the selected date.
                </p>

                <div class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-end">
                    <div class="w-full max-w-xs">
                        <label for="annual-leave-as-of" class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-200">
                            Date
                        </label>
                        <x-iso-date-input
                            id="annual-leave-as-of"
                            wire:model="annualLeaveAsOf"
                            class="fi-input block w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-800 dark:text-white"
                        />
                    </div>

                    <div>
                        <x-filament::button wire:click="calculateAnnualLeave" color="primary">
                            Calculate
                        </x-filament::button>
                    </div>
                </div>

                @if (is_array($annualLeaveResult))
                    <div class="mt-4 rounded-lg border border-gray-200 bg-gray-50 p-4 dark:border-gray-700 dark:bg-gray-800/60">
                        @if (! ($annualLeaveResult['ok'] ?? false))
                            <p class="text-sm text-warning-600 dark:text-warning-400">
                                {{ $annualLeaveResult['message'] ?? 'Could not calculate.' }}
                            </p>
                        @else
                            <div class="text-2xl font-semibold text-gray-950 dark:text-white">
                                {{ number_format((float) $annualLeaveResult['available_days'], 2) }}
                                <span class="text-base font-medium text-gray-500 dark:text-gray-400">days available</span>
                            </div>
                            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                                {{ $annualLeaveResult['seniority_rule_label'] ?? '' }}
                            </p>
                            <dl class="mt-3 grid gap-2 text-sm text-gray-700 dark:text-gray-200 sm:grid-cols-2">
                                <div>
                                    <dt class="text-gray-500 dark:text-gray-400">Contract start</dt>
                                    <dd>{{ $annualLeaveResult['contract_start'] ?? '—' }}</dd>
                                </div>
                                <div>
                                    <dt class="text-gray-500 dark:text-gray-400">As of</dt>
                                    <dd>{{ $annualLeaveResult['as_of'] ?? '—' }}</dd>
                                </div>
                                <div>
                                    <dt class="text-gray-500 dark:text-gray-400">Continuous service</dt>
                                    <dd>{{ (int) ($annualLeaveResult['completed_years'] ?? 0) }} years</dd>
                                </div>
                                <div>
                                    <dt class="text-gray-500 dark:text-gray-400">Days / year (base + seniority)</dt>
                                    <dd>
                                        {{ (int) ($annualLeaveResult['base_days_per_year'] ?? 20) }}
                                        + {{ (int) ($annualLeaveResult['seniority_extra_days'] ?? 0) }}
                                        = {{ (int) ($annualLeaveResult['days_per_year'] ?? 20) }}
                                    </dd>
                                </div>
                                <div>
                                    <dt class="text-gray-500 dark:text-gray-400">Accrued</dt>
                                    <dd>{{ number_format((float) $annualLeaveResult['accrued_days'], 2) }} days</dd>
                                </div>
                                <div>
                                    <dt class="text-gray-500 dark:text-gray-400">Used (annual leave)</dt>
                                    <dd>{{ number_format((float) $annualLeaveResult['used_days'], 2) }} working days</dd>
                                </div>
                            </dl>
                        @endif
                    </div>
                @endif
            </div>

            <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-900">
                <h3 class="text-base font-semibold text-gray-950 dark:text-white">
                    Calculate tėvadienis / mamadienis
                </h3>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                    Lithuanian DK 138§3: based on children under 12 (or disabled under 18) from Employee → Children.
                    Unused days do not carry over to the next month/quarter.
                </p>

                <div class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-end">
                    <div class="w-full max-w-xs">
                        <label for="parental-leave-as-of" class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-200">
                            Date
                        </label>
                        <x-iso-date-input
                            id="parental-leave-as-of"
                            wire:model="parentalLeaveAsOf"
                            class="fi-input block w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-800 dark:text-white"
                        />
                    </div>

                    <div>
                        <x-filament::button wire:click="calculateParentalLeave" color="primary">
                            Calculate
                        </x-filament::button>
                    </div>
                </div>

                @if (is_array($parentalLeaveResult))
                    <div class="mt-4 rounded-lg border border-gray-200 bg-gray-50 p-4 dark:border-gray-700 dark:bg-gray-800/60">
                        @if (! ($parentalLeaveResult['ok'] ?? false))
                            <p class="text-sm text-warning-600 dark:text-warning-400">
                                {{ $parentalLeaveResult['message'] ?? 'Could not calculate.' }}
                            </p>
                        @else
                            <div class="text-2xl font-semibold text-gray-950 dark:text-white">
                                {{ number_format((float) $parentalLeaveResult['available_days'], 0) }}
                                <span class="text-base font-medium text-gray-500 dark:text-gray-400">days available</span>
                            </div>
                            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                                {{ $parentalLeaveResult['rule_label'] ?? '' }}
                            </p>
                            <dl class="mt-3 grid gap-2 text-sm text-gray-700 dark:text-gray-200 sm:grid-cols-2">
                                <div>
                                    <dt class="text-gray-500 dark:text-gray-400">Children under 12</dt>
                                    <dd>{{ $parentalLeaveResult['children_under_12'] ?? 0 }}</dd>
                                </div>
                                <div>
                                    <dt class="text-gray-500 dark:text-gray-400">Disabled under 18</dt>
                                    <dd>{{ $parentalLeaveResult['children_disabled_under_18'] ?? 0 }}</dd>
                                </div>
                                <div>
                                    <dt class="text-gray-500 dark:text-gray-400">Period</dt>
                                    <dd>
                                        {{ $parentalLeaveResult['period_label'] ?? '—' }}
                                        ({{ $parentalLeaveResult['period_from'] ?? '—' }} – {{ $parentalLeaveResult['period_to'] ?? '—' }})
                                    </dd>
                                </div>
                                <div>
                                    <dt class="text-gray-500 dark:text-gray-400">Entitled / used</dt>
                                    <dd>
                                        {{ number_format((float) ($parentalLeaveResult['entitlement_days'] ?? 0), 0) }}
                                        /
                                        {{ number_format((float) ($parentalLeaveResult['used_days'] ?? 0), 0) }}
                                    </dd>
                                </div>
                            </dl>
                        @endif
                    </div>
                @endif
            </div>

            <div class="rounded-xl border border-gray-200 bg-white p-3 shadow-sm dark:border-gray-700 dark:bg-gray-900">
                <div class="mb-2 text-sm font-medium text-gray-700 dark:text-gray-200">Legend</div>
                <div class="chart-legend">
                    <span class="chart-legend__item">
                        <span class="chart-legend__dot" style="background-color: #f8fafc; border: 1px solid #cbd5e1;"></span>
                        <span>Work hours (plan / act in day cell)</span>
                    </span>
                    <span class="chart-legend__item">
                        <span class="chart-legend__dot" style="background-color: #fef3c7; border: 1px solid #f59e0b;"></span>
                        <span>Plan vs actual mismatch</span>
                    </span>
                    @foreach ($this->getLeaveTypeLegend() as $item)
                        <span class="chart-legend__item">
                            <span class="chart-legend__dot" style="background-color: {{ $item['color'] }};"></span>
                            <span>{{ $item['name'] }}</span>
                        </span>
                    @endforeach
                </div>
                <div class="mt-3 text-xs text-gray-500 dark:text-gray-400">
                    Click the gray <span class="font-medium">Plan / Act</span> block to edit hours.
                    Click empty day space, the date, or <span class="font-medium">+</span> to add leave, a business trip, or overtime.
                    Colored bars are existing requests.
                </div>
            </div>
        </div>
    </div>
</x-filament-panels::page>
