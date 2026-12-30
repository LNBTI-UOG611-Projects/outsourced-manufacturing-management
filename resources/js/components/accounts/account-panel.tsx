import {
    useRef,
    type FormEventHandler,
    type ReactNode,
    type RefObject,
} from 'react';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
    description: string;
    header?: ReactNode;
    children: ReactNode;
    footer?: ReactNode;
    formId?: string;
    onSubmit?: FormEventHandler<HTMLFormElement>;
    returnFocus?: RefObject<HTMLElement | null>;
    wide?: boolean;
};

export default function AccountPanel({
    open,
    onOpenChange,
    title,
    description,
    header,
    children,
    footer,
    formId,
    onSubmit,
    returnFocus,
    wide = false,
}: Props) {
    const opener = useRef<HTMLElement | null>(null);
    const content = (
        <>
            <div className="account-dialog-scroll min-h-0 flex-1 space-y-4 overflow-y-auto overscroll-contain p-4 [&_dl]:gap-x-4 [&_dl]:gap-y-3">
                {children}
            </div>
            {footer && (
                <div className="flex shrink-0 flex-wrap justify-end gap-2 border-t border-ash-200 bg-white p-4">
                    {footer}
                </div>
            )}
        </>
    );

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent
                side="right"
                data-account-panel=""
                className={`application-shell flex h-dvh w-full max-w-full flex-col gap-0 overflow-hidden border-ash-200 bg-white p-0 text-soft-black shadow-xl motion-reduce:animate-none ${wide ? 'sm:w-[56rem] sm:max-w-[min(56rem,100vw)]' : 'sm:w-[32rem] sm:max-w-[min(32rem,100vw)]'} [&>button]:text-ash-500`}
                onOpenAutoFocus={() => {
                    opener.current =
                        document.activeElement instanceof HTMLElement
                            ? document.activeElement
                            : null;
                }}
                onCloseAutoFocus={(event) => {
                    if (
                        document.querySelector(
                            '[data-account-panel][data-state="open"]',
                        )
                    ) {
                        event.preventDefault();
                        return;
                    }
                    const target = returnFocus?.current ?? opener.current;
                    if (target?.isConnected) {
                        event.preventDefault();
                        target.focus({ preventScroll: true });
                    }
                }}
            >
                <SheetHeader className="shrink-0 space-y-3 border-b border-ash-200 p-4 text-left">
                    <SheetTitle className="pr-8 text-lg font-semibold text-brand-blue">
                        {title}
                    </SheetTitle>
                    <SheetDescription className="sr-only">
                        {description}
                    </SheetDescription>
                    {header}
                </SheetHeader>
                {onSubmit ? (
                    <form
                        id={formId}
                        onSubmit={onSubmit}
                        className="flex min-h-0 flex-1 flex-col"
                    >
                        {content}
                    </form>
                ) : (
                    content
                )}
            </SheetContent>
        </Sheet>
    );
}
