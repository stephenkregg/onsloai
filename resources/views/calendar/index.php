<?php if ($flashMessage !== null): ?>
    <div class="admin-alert <?= e($flashMessage['type']) ?>" role="status"><?= e($flashMessage['message']) ?></div>
<?php endif; ?>

<?php if ($calendarSetup !== null): ?>
    <section class="page-heading">
        <div>
            <p class="eyebrow">YOUR WORKSPACE</p>
            <h1><?= $calendarSetup === 'name' ? 'Name your calendar' : 'Name your first calendar' ?></h1>
            <p class="page-subtitle">
                <?= $calendarSetup === 'name'
                    ? 'Your existing events are preserved. Give this calendar a name to continue.'
                    : 'Create a calendar before adding events. Your plan allows up to ' . e((string) $calendarLimit) . ' personal calendar' . ($calendarLimit === 1 ? '.' : 's.') ?>
            </p>
        </div>
    </section>
    <section class="settings-card calendar-onboarding">
        <form class="settings-form" method="post" action="<?= $calendarSetup === 'name' ? '/calendar/calendars/name' : '/calendar/calendars' ?>">
            <input type="hidden" name="_token" value="<?= e($csrfToken) ?>">
            <?php if ($calendarSetup === 'name'): ?>
                <input type="hidden" name="calendar_id" value="<?= (int) $pendingCalendar['id'] ?>">
            <?php endif; ?>
            <label for="calendar-name">
                Calendar name
                <input id="calendar-name" name="name" type="text" maxlength="80" required autofocus
                       placeholder="e.g. Personal" value="<?= $calendarSetup === 'name' ? e($pendingCalendar['name']) : '' ?>">
            </label>
            <button class="button button-small" type="submit">
                <?= $calendarSetup === 'name' ? 'Save calendar name' : 'Create calendar' ?>
            </button>
        </form>
    </section>
<?php else: ?>
    <section class="page-heading">
        <div>
            <p class="eyebrow">YOUR WORKSPACE</p>
            <h1>Calendar</h1>
            <p class="page-subtitle"><strong><?= e($selectedCalendar['name']) ?></strong> · Plan and manage events. All times are shown in UTC.</p>
        </div>
        <?php if ($selectedCalendar['can_edit']): ?>
            <a class="button button-small" href="#event-form">New event</a>
        <?php endif; ?>
    </section>

    <?php if (!$selectedCalendar['can_edit']): ?>
        <div class="admin-alert" role="status">This Team Calendar is shared with you. Only the Host Member can add or change events.</div>
    <?php endif; ?>

    <section class="calendar-panel" aria-label="<?= e($selectedCalendar['name'] . ', ' . $monthLabel) ?> calendar">
        <div class="calendar-toolbar">
            <a class="button button-small button-secondary" href="/calendar?calendar=<?= (int) $selectedCalendar['id'] ?>&amp;month=<?= e($previousMonth) ?>" aria-label="Previous month">‹</a>
            <h2><?= e($monthLabel) ?></h2>
            <a class="button button-small button-secondary" href="/calendar?calendar=<?= (int) $selectedCalendar['id'] ?>&amp;month=<?= e($nextMonth) ?>" aria-label="Next month">›</a>
        </div>
        <div class="calendar-grid" role="grid" aria-label="<?= e($monthLabel) ?>">
            <?php foreach (['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'] as $weekday): ?>
                <div class="calendar-weekday" role="columnheader"><?= e($weekday) ?></div>
            <?php endforeach; ?>
            <?php foreach ($calendarDays as $day): ?>
                <div class="calendar-day <?= $day['in_month'] ? '' : 'outside-month' ?>" role="gridcell" aria-label="<?= e($day['date']) ?>">
                    <time class="calendar-day-number" datetime="<?= e($day['date']) ?>"><?= e($day['day']) ?></time>
                    <?php foreach ($day['events'] as $event): ?>
                        <?php if ($selectedCalendar['can_edit']): ?>
                            <a class="calendar-event" href="/calendar?calendar=<?= (int) $selectedCalendar['id'] ?>&amp;month=<?= e($month) ?>&amp;edit=<?= e((string) $event['id']) ?>#event-form">
                        <?php else: ?>
                            <div class="calendar-event">
                        <?php endif; ?>
                                <time datetime="<?= e(str_replace(' ', 'T', $event['starts_at'])) ?>Z"><?= e(substr($event['starts_at'], 11, 5)) ?></time>
                                <span><?= e($event['title']) ?></span>
                        <?php if ($selectedCalendar['can_edit']): ?>
                            </a>
                        <?php else: ?>
                            </div>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>
