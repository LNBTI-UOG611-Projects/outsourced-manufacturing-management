import type { ComponentProps } from 'react';
import AccountPanel from '@/components/accounts/account-panel';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useIsMobile } from '@/hooks/use-mobile';

export default function ResponsiveFormPanel(
    props: ComponentProps<typeof AccountPanel>,
) {
    const mobile = useIsMobile();
    if (!mobile) return <AccountPanel {...props} />;
    return (
        <Dialog open={props.open} onOpenChange={props.onOpenChange}>
            <DialogContent className="application-shell flex max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] max-w-sm flex-col gap-0 overflow-hidden rounded-2xl border-ash-200 bg-white p-0 text-brand-blue [&>button]:top-2 [&>button]:right-2 [&>button]:flex [&>button]:size-10 [&>button]:items-center [&>button]:justify-center">
                <DialogHeader className="shrink-0 border-b border-ash-200 p-4 pr-12 text-left">
                    <DialogTitle className="text-base leading-snug">
                        {props.title}
                    </DialogTitle>
                    <DialogDescription className="sr-only">
                        {props.description}
                    </DialogDescription>
                    {props.header}
                </DialogHeader>
                <form
                    id={props.formId}
                    onSubmit={props.onSubmit}
                    className="flex min-h-0 flex-1 flex-col overflow-hidden"
                >
                    <div className="account-dialog-scroll min-h-0 flex-1 space-y-4 overflow-y-auto overscroll-contain p-4">
                        {props.children}
                    </div>
                    {props.footer && (
                        <div className="flex shrink-0 flex-wrap justify-end gap-2 border-t border-ash-200 bg-white p-4">
                            {props.footer}
                        </div>
                    )}
                </form>
            </DialogContent>
        </Dialog>
    );
}
