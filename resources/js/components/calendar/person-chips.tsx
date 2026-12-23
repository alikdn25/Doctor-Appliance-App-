import { useState } from 'react';
import type { Lane } from '@/components/calendar/types';
import { useTrans } from '@/lib/i18n';

/** "All", "Me", or one person's id; kept on the device (December 23 task). */
export type CalendarPerson = 'all' | 'me' | number;

const KEY = 'calendar.person';

export function useCalendarPerson(lanes: Lane[]) {
    const [person, setPerson] = useState<CalendarPerson>(() => {
        try {
            // The old list of hidden people is gone.
            localStorage.removeItem('calendar.hiddenPeople');
            const saved = localStorage.getItem(KEY);

            return saved === 'me'
                ? 'me'
                : saved
                  ? Number(saved) || 'all'
                  : 'all';
        } catch {
            return 'all';
        }
    });
    const choose = (next: CalendarPerson) => {
        setPerson(next);
        try {
            localStorage.setItem(KEY, String(next));
        } catch {
            // Storage unavailable (private mode): the choice lasts for this page only.
        }
    };
    const lane =
        person === 'all'
            ? undefined
            : lanes.find((l) => (person === 'me' ? l.me : l.id === person));

    // Somebody who left the team, or another company: everyone again.
    return { person: lane ? person : ('all' as const), lane, choose };
}

/** The row over the schedule: All, Me, then every technician by name. */
export function PersonChips({
    lanes,
    value,
    onChange,
}: {
    lanes: Lane[];
    value: CalendarPerson;
    onChange: (person: CalendarPerson) => void;
}) {
    const t = useTrans();
    const people = lanes.filter((lane) => lane.id !== null);

    if (people.length < 2) {
        return null;
    }

    const chips: { value: CalendarPerson; label: string }[] = [
        { value: 'all', label: t('calendar.person_all') },
        ...people.map((lane) => ({
            value: lane.me ? ('me' as const) : lane.id!,
            label: lane.me ? t('calendar.person_me') : (lane.name ?? ''),
        })),
    ];

    return (
        <div
            role="radiogroup"
            aria-label={t('calendar.people')}
            className="flex gap-2 overflow-x-auto pt-0.5 pb-1.5"
            data-test="calendar-people"
        >
            {chips.map((chip) => (
                <button
                    key={chip.value}
                    type="button"
                    role="radio"
                    aria-checked={value === chip.value}
                    data-state={value === chip.value ? 'on' : 'off'}
                    onClick={() => onChange(chip.value)}
                    className="da-chip da-press min-h-11 shrink-0 rounded-2xl px-4 text-sm font-semibold whitespace-nowrap"
                    data-test={`person-${chip.value}`}
                >
                    {chip.label}
                </button>
            ))}
        </div>
    );
}
