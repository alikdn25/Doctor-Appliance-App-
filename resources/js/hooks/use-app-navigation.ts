import { usePage } from '@inertiajs/react';
import type { InertiaLinkProps } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';
import {
    BadgeDollarSign,
    BarChart3,
    BookOpen,
    Bot,
    Building,
    Building2,
    CalendarCheck,
    CalendarDays,
    Car,
    ClipboardList,
    Contact,
    History,
    LayoutGrid,
    MapPin,
    MessageSquare,
    Package,
    Percent,
    Receipt,
    ShoppingCart,
    Smartphone,
    Sparkles,
    Star,
    Tags,
    Trash2,
    Users,
    Wallet,
} from 'lucide-react';
import { calendar, dashboard, expensesHub, map as mapPage } from '@/routes';
import { index as adminCompanies } from '@/routes/admin/companies';
import { index as assistantPage } from '@/routes/assistant';
import { index as brands } from '@/routes/brands';
import { index as cabinetPage } from '@/routes/cabinet';
import { bookingBot, changeLog } from '@/routes/company';
import { edit as googleProfiles } from '@/routes/company/google-profiles';
import { edit as messaging } from '@/routes/company/messaging';
import { edit as services } from '@/routes/company/services';
import { edit as companySettings } from '@/routes/company/settings';
import { index as customers } from '@/routes/customers';
import { index as expenses } from '@/routes/expenses';
import { index as invoices } from '@/routes/invoices';
import { index as jobs, mine as myJobs } from '@/routes/jobs';
import { index as messageInbox } from '@/routes/messages';
import { index as partsPage } from '@/routes/parts';
import { index as shoppingList } from '@/routes/shopping-list';
import { index as statistics } from '@/routes/statistics';
import { index as taxes } from '@/routes/taxes';
import { index as team } from '@/routes/team';
import { index as technicians } from '@/routes/technicians';
import { index as trash } from '@/routes/trash';
import { index as trips } from '@/routes/trips';

type Href = NonNullable<InertiaLinkProps['href']>;

export type AppNavItem = {
    key: string;
    /** Translation key. */
    title: string;
    href: Href;
    icon: LucideIcon;
    badge?: number;
};

export type AppNavGroup = {
    key: 'main' | 'money' | 'company' | 'platform';
    label: string;
    items: AppNavItem[];
};

export type AppNavigation = {
    /** Phone bottom bar (UX-REDESIGN §5.1, §22), without More. */
    bottom: (AppNavItem & { primary?: boolean })[];
    /** Every section, in groups: the desktop sidebar and the More sheet. */
    groups: AppNavGroup[];
    /** Root screens (the bottom bar's): no back arrow. */
    rootPaths: string[];
    home: Href;
    /** Automatic texting: the inbox is a header icon on Today and Jobs instead of a More item. */
    inboxInHeader: boolean;
    messages: AppNavItem | null;
};

const toUrl = (href: Href) => (typeof href === 'string' ? href : href.url);
const pathOf = (href: Href) => new URL(toUrl(href), 'http://x').pathname;

/**
 * The app's navigation, from the person's permissions, role and chosen menu (Field / Office). One source for the
 * bottom bar, the More sheet and the desktop sidebar, so they never disagree.
 */
export function useAppNavigation(): AppNavigation {
    const { auth, unreadMessages } = usePage().props;
    const can = auth.can ?? {};
    const role = auth.role?.value;
    const isOwner = role === 'owner';
    const office = auth.user?.menu_mode === 'office';
    const smsAutomatic = auth.company?.sms_mode === 'automatic';
    const item = (
        key: string,
        title: string,
        href: Href,
        icon: LucideIcon,
        badge?: number,
    ): AppNavItem => ({ key, title, href, icon, badge });

    const today =
        can.viewMyJobs && item('today', 'nav.today', myJobs(), CalendarCheck);
    const calendarItem =
        can.viewCalendar &&
        item('calendar', 'nav.calendar', calendar(), CalendarDays);
    // The Map tab (owner's task, Oct 24): every role and menu; a technician sees their own jobs there.
    const map = can.viewMap && item('map', 'nav.map', mapPage(), MapPin);
    const jobsItem =
        can.viewJobs && item('jobs', 'nav.jobs', jobs(), ClipboardList);
    const invoicesItem =
        can.viewInvoices &&
        item('invoices', 'nav.invoices', invoices(), Receipt);
    const messages =
        can.viewMessageInbox &&
        item(
            'messages',
            'nav.sms_inbox',
            messageInbox(),
            MessageSquare,
            unreadMessages ?? 0,
        );
    const mileage =
        can.viewBusinessExpenses &&
        item('mileage', 'nav.mileage', trips(), Car);
    const myExpenses =
        can.viewBusinessExpenses &&
        item('my-expenses', 'nav.my_expenses', expenses(), Wallet);

    // A technician's money, jobs to close and statistics, view only (December 24 task).
    const cabinet =
        can.viewCabinet &&
        item('cabinet', 'nav.my_cabinet', cabinetPage(), BadgeDollarSign);
    // Each person's own shopping list (December 3 task), in More for everyone.
    const shopping =
        can.useShoppingList &&
        item(
            'shopping-list',
            'nav.shopping_list',
            shoppingList(),
            ShoppingCart,
        );

    // Technicians (and anyone without the office screens) work in the field.
    const fieldWorker = !can.viewJobs;

    // Booking, expenses, trips and tasks start from the round "+" above the bar (owner's task, Oct 24).
    // Map sits in every bar; a technician's My expenses is in More.
    const bottom = (
        can.isSales
            ? // Sales: their invoices, customers and texts (December 3 task).
              [
                  invoicesItem,
                  can.viewCustomers &&
                      item('customers', 'nav.customers', customers(), Contact),
                  messages,
              ]
            : fieldWorker
              ? // A technician's own schedule is in the calendar too (December 23 task).
                [today, calendarItem, map, mileage]
              : [today, calendarItem, map, office ? jobsItem : invoicesItem]
    ).filter(Boolean) as AppNavigation['bottom'];

    // My menu (owner's update, October 24): Field is for going on calls — jobs of the day, customers, invoices,
    // mileage and expenses; Office runs the business — the Jobs list, reports, team and company settings.
    // People who cannot choose keep the menu of their role.
    const field = !fieldWorker && !!auth.user?.can_choose_menu && !office;

    // Booking (Quick booking · Book customer) lives only in the round "+" (owner's task of November 23).
    const main = [
        today && { ...today, title: 'nav.my_jobs' },
        cabinet,
        // The technicians' cabinets and payouts, the Owner only; Solo has no technicians.
        can.managePayouts &&
            !auth.company?.works_alone &&
            item(
                'technicians',
                'nav.technicians',
                technicians(),
                BadgeDollarSign,
            ),
        calendarItem,
        map,
        !field && jobsItem,
        can.viewCustomers &&
            item('customers', 'nav.customers', customers(), Contact),
        invoicesItem,
        // Parts to order and on the way (owner's task of November 19).
        can.viewJobs && item('parts', 'nav.parts', partsPage(), Package),
        // With automatic texting the inbox sits in the header of Today and Jobs as well.
        messages,
        can.useAssistant &&
            item('assistant', 'nav.assistant', assistantPage(), Sparkles),
        shopping,
        // The app takes cards by a tap: for everyone who takes payments (December 29 task).
        ['owner', 'admin', 'technician'].includes(role ?? '') &&
            item('android', 'nav.android_app', '/android', Smartphone),
    ].filter(Boolean) as AppNavItem[];

    const fieldMoney = [
        mileage,
        fieldWorker
            ? myExpenses
            : can.viewBusinessExpenses &&
              item('expenses', 'nav.business_expenses', expenses(), Wallet),
    ].filter(Boolean) as AppNavItem[];

    const money = field
        ? fieldMoney
        : ((isOwner
              ? [
                    // Statistics (owner's task of November 24) holds the reports too; the Owner only.
                    item(
                        'statistics',
                        'nav.statistics',
                        statistics(),
                        BarChart3,
                    ),
                    item(
                        'expenses-hub',
                        'nav.expenses_and_taxes',
                        expensesHub(),
                        Wallet,
                    ),
                ]
              : [
                    fieldWorker
                        ? myExpenses
                        : can.viewBusinessExpenses &&
                          item(
                              'expenses',
                              'nav.business_expenses',
                              expenses(),
                              Wallet,
                          ),
                    mileage,
                ]
          ).filter(Boolean) as AppNavItem[]);

    // Field keeps only the company settings (Solo / Team, the company's details); the rest is in Office.
    const fieldCompany = [
        can.manageCompany &&
            item(
                'company-settings',
                'nav.company_settings',
                companySettings(),
                Building,
            ),
    ].filter(Boolean) as AppNavItem[];

    const company =
        field && !fieldWorker
            ? fieldCompany
            : ([
                  auth.company &&
                      item(
                          'getting-started',
                          'nav.getting_started',
                          dashboard(),
                          LayoutGrid,
                      ),
                  can.viewBrands &&
                      item('brands', 'nav.brands', brands(), Tags),
                  // Solo has no Team section (Settings → Solo / Team).
                  can.manageTeam &&
                      !auth.company?.works_alone &&
                      item('team', 'nav.team', team(), Users),
                  can.viewTaxes && item('taxes', 'nav.taxes', taxes(), Percent),
                  can.manageCatalog &&
                      item('services', 'nav.services', services(), BookOpen),
                  can.manageCatalog &&
                      item(
                          'google-reviews',
                          'nav.google_reviews',
                          googleProfiles(),
                          Star,
                      ),
                  can.manageCompany &&
                      item(
                          'messaging',
                          'nav.messaging',
                          messaging(),
                          MessageSquare,
                      ),
                  can.manageCompany &&
                      item(
                          'company-settings',
                          'nav.company_settings',
                          companySettings(),
                          Building,
                      ),
                  can.viewTrash &&
                      item('trash', 'nav.deleted_items', trash(), Trash2),
                  can.viewChangeLog &&
                      item(
                          'change-log',
                          'nav.change_log',
                          changeLog(),
                          History,
                      ),
                  can.viewChangeLog &&
                      item('booking-bot', 'nav.booking_bot', bookingBot(), Bot),
              ].filter(Boolean) as AppNavItem[]);

    const platform = auth.user?.is_super_admin
        ? [item('companies', 'nav.companies', adminCompanies(), Building2)]
        : [];

    const groups = (
        [
            {
                key: 'main',
                label: 'nav.group_main',
                items: auth.company ? main : [],
            },
            {
                key: 'money',
                label: 'nav.group_money',
                items: auth.company ? money : [],
            },
            {
                key: 'company',
                label: 'nav.group_company',
                items: auth.company ? company : [],
            },
            { key: 'platform', label: 'nav.group_platform', items: platform },
        ] satisfies AppNavGroup[]
    ).filter((group) => group.items.length > 0);

    return {
        bottom: auth.company ? bottom : [],
        groups,
        rootPaths: (auth.company ? bottom : []).map((b) => pathOf(b.href)),
        home: today ? today.href : can.isSales ? invoices() : dashboard(),
        inboxInHeader: smsAutomatic && Boolean(messages),
        messages: messages || null,
    };
}

/** The path of a link, for comparing with the current page. */
export function navPath(href: Href): string {
    return pathOf(href);
}
