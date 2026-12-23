import type { ChangeEvent, ComponentProps, FocusEvent } from 'react';
import { useRef } from 'react';
import { Input } from '@/components/ui/input';
import type { TypedPhone } from '@/lib/phone';
import { caretAfterDigits, formatPhone, typePhone } from '@/lib/phone';

const digitCount = (value: string) => value.replace(/\D/g, '').length;

/**
 * Phone number field: the phone keypad, only characters a number can contain. A US or Canadian number takes its form
 * ("+1 (604) 555-0142") with its last digit, any other number when the field is left; deleting and editing in the
 * middle keep the caret where it was. A number that cannot be read stays as typed and is never an error here.
 */
export function PhoneInput({
    value,
    onChange,
    onBlur,
    country = 'US',
    ...props
}: Omit<ComponentProps<typeof Input>, 'value' | 'onChange' | 'type'> & {
    value: string;
    onChange: (value: string) => void;
    country?: string;
}) {
    const last = useRef<TypedPhone>({ value, addedCode: false });

    const change = (event: ChangeEvent<HTMLInputElement>) => {
        const field = event.target;
        const raw = field.value;
        const caret = field.selectionStart ?? raw.length;
        const before =
            last.current.value === value
                ? last.current
                : { value, addedCode: false };
        const next = typePhone(before, raw, country);
        last.current = next;

        if (next.value !== raw) {
            // The digits after the caret stay after it. Written here, so React has nothing left to change (a value it
            // writes itself would send the caret to the end).
            const after = digitCount(raw.slice(caret));
            field.value = next.value;
            const position =
                after === 0
                    ? next.value.length
                    : caretAfterDigits(
                          next.value,
                          digitCount(next.value) - after,
                      );
            field.setSelectionRange(position, position);
        }
        onChange(next.value);
    };

    const blur = (event: FocusEvent<HTMLInputElement>) => {
        const formatted = formatPhone(value, country);
        if (formatted !== value) {
            onChange(formatted);
        }
        onBlur?.(event);
    };

    return (
        <Input
            type="tel"
            inputMode="tel"
            autoComplete="tel"
            maxLength={32}
            value={value}
            onChange={change}
            onBlur={blur}
            {...props}
        />
    );
}
