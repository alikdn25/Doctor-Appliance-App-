import { useFlashToast } from '@/hooks/use-flash-toast';
import { Toaster as Sonner, type ToasterProps } from 'sonner';

function Toaster({ ...props }: ToasterProps) {
    useFlashToast();

    return (
        <Sonner
            theme="light"
            className="toaster group"
            // At the bottom, above the pinned action bar and tab bar, so it never covers a screen's title.
            position="bottom-center"
            mobileOffset={{
                bottom: 'calc(6.5rem + env(safe-area-inset-bottom))',
            }}
            duration={3000}
            style={
                {
                    '--normal-bg': 'var(--popover)',
                    '--normal-text': 'var(--popover-foreground)',
                    '--normal-border': 'var(--border)',
                } as React.CSSProperties
            }
            {...props}
        />
    );
}

export { Toaster };
