import { Copy, MessageSquareText } from 'lucide-react';
import QRCode from 'qrcode';
import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useTrans } from '@/lib/i18n';
import { smsUrl } from '@/lib/sms';
import { toast } from '@/lib/toast';

export type SentLink = {
    url: string;
    amount: string;
    phone: string | null;
    text: string;
};

/** "Send payment link": the QR code for what is left now, Text and Copy. The customer's payment comes in by itself. */
export function PaymentLinkDialog({
    link,
    onClose,
}: {
    link: SentLink | null;
    onClose: () => void;
}) {
    const t = useTrans();
    const [qr, setQr] = useState<string | null>(null);

    useEffect(() => {
        let gone = false;
        setQr(null);
        if (link) {
            QRCode.toDataURL(link.url, { margin: 1, width: 480 })
                .then((data) => !gone && setQr(data))
                .catch(() => {});
        }

        return () => {
            gone = true;
        };
    }, [link]);

    const copy = async () => {
        if (!link) return;
        try {
            await navigator.clipboard.writeText(link.url);
            toast.success(t('charges.link.copied'));
        } catch {
            window.prompt(t('charges.link.copy'), link.url);
        }
    };

    return (
        <Dialog open={link !== null} onOpenChange={(o) => !o && onClose()}>
            <DialogContent
                className="max-h-[90svh] overflow-y-auto sm:max-w-md"
                data-test="payment-link-dialog"
            >
                <DialogHeader>
                    <DialogTitle>
                        {t('charges.link.title', {
                            amount: link?.amount ?? '',
                        })}
                    </DialogTitle>
                    <DialogDescription>
                        {t('charges.link.hint')}
                    </DialogDescription>
                </DialogHeader>
                {qr && (
                    <img
                        src={qr}
                        alt={t('charges.link.title', {
                            amount: link?.amount ?? '',
                        })}
                        className="mx-auto aspect-square w-full max-w-56 rounded-2xl bg-white p-2"
                    />
                )}
                {link && (
                    <div className="grid gap-2">
                        {link.phone && (
                            <Button asChild size="lg">
                                <a
                                    href={smsUrl(link.phone, link.text)}
                                    data-test="payment-link-text"
                                >
                                    <MessageSquareText />{' '}
                                    {t('charges.link.text_button')}
                                </a>
                            </Button>
                        )}
                        <Button
                            type="button"
                            variant="outline"
                            size="lg"
                            onClick={() => void copy()}
                            data-test="payment-link-copy"
                        >
                            <Copy /> {t('charges.link.copy')}
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            size="lg"
                            onClick={onClose}
                            data-test="payment-link-done"
                        >
                            {t('charges.link.done')}
                        </Button>
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
}
