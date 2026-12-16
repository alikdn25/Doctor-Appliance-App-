/**
 * The app is always light (owner's task of December 16): the phone's or browser's dark mode never changes it, the
 * `.dark` class is never put on <html>, and an old "system" / "dark" choice saved on the device is replaced by "light".
 */
export type ResolvedAppearance = 'light';
export type Appearance = 'light';

export type UseAppearanceReturn = {
    readonly appearance: Appearance;
    readonly resolvedAppearance: ResolvedAppearance;
};

const setCookie = (name: string, value: string, days = 365): void => {
    const maxAge = days * 24 * 60 * 60;
    document.cookie = `${name}=${value};path=/;max-age=${maxAge};SameSite=Lax`;
};

export function initializeTheme(): void {
    if (typeof window === 'undefined') {
        return;
    }

    try {
        if (localStorage.getItem('appearance') !== 'light') {
            localStorage.setItem('appearance', 'light');
        }
    } catch {
        // Storage blocked: nothing to clean.
    }
    setCookie('appearance', 'light');

    document.documentElement.classList.remove('dark');
    document.documentElement.style.colorScheme = 'light';
}

export function useAppearance(): UseAppearanceReturn {
    return { appearance: 'light', resolvedAppearance: 'light' } as const;
}
