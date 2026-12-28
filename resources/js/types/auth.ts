export type User = {
    id: number;
    name: string;
    email: string;
    phone?: string | null;
    avatar?: string;
    is_super_admin: boolean;
    two_factor_enabled?: boolean;
    /** Bottom menu: Field (works on calls) or Office (runs the team), UX-REDESIGN §22. */
    menu_mode: 'field' | 'office';
    can_choose_menu: boolean;
    /** Language of the app's microphone. */
    dictation_language?: 'en' | 'ru';
    [key: string]: unknown;
};

export type CurrentCompany = {
    id: number;
    name: string;
    country: string;
    currency: string;
    currency_decimals: number;
    /** automatic, technician_phone or off (SPEC §7.7). */
    sms_mode: string;
    /** Regional format (BCP 47) for dates, times and numbers, e.g. en-US. */
    locale: string;
    timezone: string;
    timezone_pending?: boolean;
    vertical: 'appliance_repair' | 'handyman';
    tracks_appliances: boolean;
    prices_include_tax: boolean;
    /** One person does every job: no technician choice anywhere. */
    works_alone: boolean;
    address: { region_label: string; postal_label: string; order: string };
    /** Google Maps browser key for address suggestions; null = type addresses by hand. */
    google_maps_key: string | null;
    /** Address suggestions are limited to this box (Company → Service area); null = the whole country. */
    service_area?: ServiceArea | null;
    google_maps_map_id: string;
};

export type Permissions = {
    viewMessageInbox?: boolean;
    viewBusinessExpenses?: boolean;
    viewCustomers?: boolean;
    viewJobs?: boolean;
    createJobs?: boolean;
    /** Book customer: the office, and a technician with "Can book jobs" (for themselves). */
    bookJobs?: boolean;
    quickBooking?: boolean;
    useAssistant?: boolean;
    runAppReview?: boolean;
    createTasks?: boolean;
    takeCharges?: boolean;
    viewInvoices?: boolean;
    createInvoices?: boolean;
    viewMyJobs?: boolean;
    viewCalendar?: boolean;
    viewMap?: boolean;
    manageCatalog?: boolean;
    manageCompany?: boolean;
    viewBrands?: boolean;
    manageTeam?: boolean;
    viewTaxes?: boolean;
    viewTrash?: boolean;
    viewChangeLog?: boolean;
    viewCabinet?: boolean;
    managePayouts?: boolean;
    useShoppingList?: boolean;
    isSales?: boolean;
};

export type Auth = {
    user: User;
    company: CurrentCompany | null;
    role: { value: string; label: string } | null;
    companies: { id: number; name: string }[];
    can: Permissions;
    /** Notifications not read yet (Settings → Notifications). */
    unreadNotifications?: number;
};

export type Impersonation = {
    userName: string;
    companyName: string | null;
} | null;

export type TwoFactorSetupData = {
    svg: string;
    url: string;
};

export type TwoFactorSecretKey = {
    secretKey: string;
};

export type Option = { value: string; label: string };

/** A south/north/west/east box in degrees (Company → Service area). */
export type ServiceArea = {
    south: number;
    north: number;
    west: number;
    east: number;
};
