import { Form } from '@inertiajs/react';
import { LogOut, Monitor } from 'lucide-react';
import whiteLogo from '@/assets/brand/white_logo.svg';
import { logout } from '@/routes';
export default function LargerScreenRequired() {
    return (
        <main className="application-shell flex min-h-dvh flex-col bg-background text-foreground">
            <div className="flex justify-center bg-[#0f2340] px-6 py-8">
                <img
                    src={whiteLogo}
                    alt="IOMDMS"
                    width={1588}
                    height={301}
                    className="h-auto w-52 max-w-full object-contain"
                />
            </div>
            <div className="flex flex-1 flex-col items-center justify-center px-6 py-10 text-center">
                <div className="mb-6 flex size-16 items-center justify-center rounded-2xl bg-brand-blue-light text-brand-blue">
                    <Monitor aria-hidden="true" className="size-8" />
                </div>
                <h1 className="text-2xl font-semibold tracking-tight">
                    Larger Screen Required
                </h1>
                <p className="mt-4 max-w-sm text-sm leading-relaxed text-ash-600">
                    This workspace is designed for desktop and tablet devices.
                    Please use a larger screen to continue.
                </p>
                <Form {...logout.form()} className="mt-8 w-full max-w-xs">
                    {({ processing }) => (
                        <button
                            type="submit"
                            disabled={processing}
                            className="flex min-h-12 w-full items-center justify-center gap-2 rounded-lg bg-brand-red px-4 text-sm font-medium text-white hover:bg-brand-red-hover focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-red disabled:opacity-60"
                        >
                            <LogOut aria-hidden="true" className="size-4" />
                            {processing ? 'Logging out?' : 'Logout'}
                        </button>
                    )}
                </Form>
            </div>
        </main>
    );
}
