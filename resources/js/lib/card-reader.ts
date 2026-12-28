import { Capacitor, registerPlugin } from '@capacitor/core';
import type { PluginListenerHandle } from '@capacitor/core';

/**
 * The card reader in the Android app (owner's task of November 21): a Capacitor plugin written in Kotlin
 * (android/app/src/main/java/.../SquareReaderPlugin.kt) around the Square Mobile Payments SDK. In a browser the plugin
 * is not there: Card is hidden and only Cash and E-transfer are offered.
 */
export type CardReader = {
    id: string;
    name: string | null;
    model: string;
    serial: string | null;
    /** ready | connecting | unavailable | faulty */
    status: string;
    battery: number | null;
    charging: boolean;
};

export type ReaderSession = {
    application_id: string;
    access_token: string;
    location_id: string;
    environment: string;
};

/** Sent by the plugin with every error, plus the SDK's own debug fields on a Square failure. */
export type ReaderDiagnostics = {
    sdkVersion?: string;
    device?: string;
    android?: string;
    appVersion?: string;
    appBuild?: string;
    applicationId?: string;
    signingSha256?: string | null;
    nfc?: string;
    environment?: string;
    authorized?: boolean;
    sdkLocationId?: string | null;
    sdkLocationName?: string | null;
    debugCode?: string | null;
    debugMessage?: string | null;
    details?: string[];
    raw?: string;
};

export type CardDevice = 'phone' | 'reader';

export type PhoneReadiness = {
    configured: boolean;
    authorized: boolean;
    android_ok: boolean;
    android_min: string;
    nfc: 'on' | 'off' | 'none' | 'unknown';
    /** What Square says about the phone; null before the company is authorized. */
    capable: boolean | null;
    /** The phone itself as a reader (model TAP_TO_PAY): none until Square has it. */
    status: 'ready' | 'connecting' | 'unavailable' | 'faulty' | 'none';
    /** Square readers paired with this phone (Tap to Pay needs them disconnected). */
    paired: number;
    detail: string | null;
};

type SquareReaderPlugin = {
    authorize(options: {
        accessToken: string;
        locationId: string;
    }): Promise<{ authorized: boolean; location: string | null }>;
    isAuthorized(): Promise<{ authorized: boolean; locationId: string | null }>;
    deauthorize(): Promise<void>;
    requestReaderPermissions(options?: {
        phone?: boolean;
    }): Promise<{ granted: boolean }>;
    readers(): Promise<{ readers: CardReader[] }>;
    pair(): Promise<{ paired: boolean }>;
    stopPairing(): Promise<void>;
    forget(options: { id: string }): Promise<void>;
    retryConnection(options: { id: string }): Promise<void>;
    showSettings(): Promise<void>;
    charge(options: {
        amount: number;
        currency: string;
        referenceId: string;
        note: string;
        paymentAttemptId: string;
        /** "phone" = Tap to Pay, "reader" = the paired Square reader. */
        device?: CardDevice;
    }): Promise<{ paymentId: string; status: string }>;
    /** The phone, the app build and the SDK (sent with every failed payment). */
    diagnostics(): Promise<ReaderDiagnostics>;
    /** Whether this phone can take cards by itself (Tap to Pay); nothing is changed. */
    phoneReadiness(): Promise<PhoneReadiness>;
    /** Forgets every paired reader: Square shows Tap to Pay only without one. */
    forgetReaders(): Promise<{ forgotten: number }>;
    openNfcSettings(): Promise<void>;
    /** Cancels the payment the reader is waiting for (Cancel on Take payment). */
    cancelPayment(): Promise<{ cancelled: boolean }>;
    addListener(
        event: 'readerChanged',
        callback: (data: { readers: CardReader[] }) => void,
    ): Promise<PluginListenerHandle>;
};

export const SquareReader = registerPlugin<SquareReaderPlugin>('SquareReader');

/** True only inside the Android app that carries the card reader plugin. */
export function hasCardReader(): boolean {
    try {
        return (
            Capacitor.isNativePlatform() &&
            Capacitor.isPluginAvailable('SquareReader')
        );
    } catch {
        return false;
    }
}

export type ReaderErrorInfo = {
    code: string;
    message: string;
    data: ReaderDiagnostics;
};

/**
 * An error from the plugin: the SDK's error code (CANCELED, TIMEOUT, NOT_AUTHORIZED …), its message and, from the
 * native side, debugCode, debugMessage, details and what the phone and the app build are.
 */
export function readerError(error: unknown): ReaderErrorInfo {
    const e = error as {
        code?: string;
        message?: string;
        data?: ReaderDiagnostics;
    } | null;

    return {
        code: typeof e?.code === 'string' ? e.code : 'UNKNOWN',
        message: typeof e?.message === 'string' ? e.message : String(error),
        data: e?.data && typeof e.data === 'object' ? e.data : {},
    };
}

/** The full SDK error as text, shown on the screen exactly as Square returned it. */
export function readerErrorText(info: ReaderErrorInfo): string {
    const lines = [`Error code: ${info.code}`, `Message: ${info.message}`];
    if (info.data.debugCode) lines.push(`debugCode: ${info.data.debugCode}`);
    if (info.data.debugMessage)
        lines.push(`debugMessage: ${info.data.debugMessage}`);
    if (info.data.details && info.data.details.length > 0)
        lines.push(`details: ${info.data.details.join(' | ')}`);

    return lines.join('\n');
}

/**
 * Authorizes the SDK with the company's Square token and location from the server, unless it already is for this
 * location. The token is never stored by the web page.
 */
export async function ensureReaderAuthorized(
    sessionUrl: string,
): Promise<void> {
    const response = await fetch(sessionUrl, {
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        },
    });
    const body = await response.json().catch(() => null);

    if (!response.ok) {
        throw Object.assign(new Error(body?.message ?? 'Square'), {
            code: 'NOT_CONNECTED',
        });
    }

    const session = body as ReaderSession;
    const state = await SquareReader.isAuthorized();

    if (state.authorized && state.locationId === session.location_id) {
        return;
    }

    if (state.authorized) {
        await SquareReader.deauthorize();
    }

    await SquareReader.authorize({
        accessToken: session.access_token,
        locationId: session.location_id,
    });
}

/** The phone itself, in the SDK's list of readers. */
export const isPhoneReader = (reader: CardReader): boolean =>
    reader.model.toUpperCase().includes('TAP_TO_PAY');

/** Square readers paired with this phone (without the phone itself). */
export async function pairedReaders(): Promise<CardReader[]> {
    const { readers } = await SquareReader.readers();

    return readers.filter((reader) => !isPhoneReader(reader));
}

export type PhoneReason =
    | 'nfc_off'
    | 'nfc_none'
    | 'offline'
    | 'android_old'
    | 'not_supported'
    | 'square'
    | 'not_configured'
    | 'permissions'
    | 'app_old'
    | 'reader_paired'
    | 'not_ready'
    | 'unknown';

export type PhoneCheck = {
    ready: boolean;
    reason: PhoneReason | null;
    /** For the reason's text: the Android version needed, or the error. */
    version?: string;
    error?: string;
};

const not = (reason: PhoneReason, more: Partial<PhoneCheck> = {}) => ({
    ready: false,
    reason,
    ...more,
});

/** Why the phone cannot take cards, by what the plugin said; null = nothing against it. */
export function phoneProblem(state: PhoneReadiness): PhoneCheck | null {
    if (!state.configured) return not('not_configured');
    if (!state.android_ok)
        return not('android_old', { version: state.android_min });
    if (state.nfc === 'none') return not('nfc_none');
    if (state.nfc === 'off') return not('nfc_off');
    if (state.capable === false) return not('not_supported');

    return null;
}

/**
 * "Tap on this phone: Ready / Not available": Android, NFC, internet, the company's Square and the phone itself. With
 * a reader paired the phone is not in Square's list yet: that is fine, the reader is disconnected before the payment
 * (reader_paired). `waitMs`: how long Square may take to get the phone ready.
 */
export async function checkPhone(
    sessionUrl: string,
    { waitMs = 0 }: { waitMs?: number } = {},
): Promise<PhoneCheck> {
    try {
        let state = await SquareReader.phoneReadiness();
        const early = phoneProblem(state);
        if (early) return early;
        if (navigator.onLine === false) return not('offline');
        const { granted } = await SquareReader.requestReaderPermissions({
            phone: true,
        });
        if (!granted) return not('permissions');
        await ensureReaderAuthorized(sessionUrl);

        const until = Date.now() + waitMs;
        for (;;) {
            state = await SquareReader.phoneReadiness();
            const problem = phoneProblem(state);
            if (problem) return problem;
            if (state.status === 'ready') return { ready: true, reason: null };
            if (state.paired > 0)
                return { ready: true, reason: 'reader_paired' };
            if (Date.now() >= until) break;
            await new Promise((resolve) => window.setTimeout(resolve, 1000));
        }

        return not('not_ready', { error: state.detail ?? undefined });
    } catch (error) {
        const { code, message } = readerError(error);
        if (code === 'UNIMPLEMENTED') return not('app_old');
        if (code === 'NOT_CONNECTED') return not('square');
        if (code === 'NOT_CONFIGURED') return not('not_configured');
        if (navigator.onLine === false) return not('offline');

        return not('unknown', { error: message });
    }
}

/** A browser on an Android phone: the app can be installed there. */
export const isAndroidBrowser = (): boolean =>
    typeof navigator !== 'undefined' &&
    /android/i.test(navigator.userAgent) &&
    !hasCardReader();
