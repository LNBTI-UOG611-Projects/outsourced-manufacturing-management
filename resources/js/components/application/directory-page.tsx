import {
    Children,
    Fragment,
    cloneElement,
    isValidElement,
    useEffect,
    useRef,
    type PropsWithChildren,
    type ReactNode,
} from 'react';
import { scrollRevealState } from '@/lib/scroll-reveal';

function flattenSections(children: ReactNode, prefix = ''): ReactNode[] {
    return Children.toArray(children).flatMap((child, index) => {
        const key = `${prefix}${index}`;
        if (isValidElement<{ children?: ReactNode }>(child)) {
            if (child.type === Fragment) {
                return flattenSections(child.props.children, `${key}.`);
            }
            return [cloneElement(child, { key })];
        }
        return [child];
    });
}

function containsResults(child: ReactNode): boolean {
    if (!isValidElement<{ className?: string; children?: ReactNode }>(child)) {
        return false;
    }
    return (
        child.props.className?.split(' ').includes('application-results') ===
            true || Children.toArray(child.props.children).some(containsResults)
    );
}

function ScrollRevealHeader({ children }: PropsWithChildren) {
    const header = useRef<HTMLDivElement>(null);

    useEffect(() => {
        const element = header.current;
        if (!element) return;
        let state = { position: Math.max(0, window.scrollY), revealed: true };
        let frame = 0;
        const measure = () => {
            element.style.setProperty(
                '--reveal-header-height',
                `${Math.ceil(element.getBoundingClientRect().height) + 16}px`,
            );
        };
        const update = () => {
            frame = 0;
            state = scrollRevealState(state, window.scrollY);
            const editing =
                element.contains(document.activeElement) &&
                document.activeElement?.matches(
                    'input, textarea, select, [contenteditable="true"]',
                );
            element.dataset.revealed = String(state.revealed || editing);
            element.dataset.scrolled = String(window.scrollY > 12);
        };
        const onScroll = () => {
            if (!frame) frame = window.requestAnimationFrame(update);
        };
        const onFocus = () => {
            element.dataset.revealed = 'true';
        };
        measure();
        const observer = new ResizeObserver(measure);
        observer.observe(element);
        window.addEventListener('scroll', onScroll, { passive: true });
        element.addEventListener('focusin', onFocus);
        return () => {
            window.removeEventListener('scroll', onScroll);
            element.removeEventListener('focusin', onFocus);
            observer.disconnect();
            window.cancelAnimationFrame(frame);
        };
    }, []);

    return (
        <div
            ref={header}
            data-revealed="true"
            className="application-reveal-header space-y-4"
        >
            {children}
        </div>
    );
}

export default function DirectoryPage({
    children,
    className = '',
}: PropsWithChildren<{ className?: string }>) {
    const sections = flattenSections(children);
    const resultsIndex = sections.findIndex(containsResults);
    return (
        <div className={`application-directory ${className}`}>
            {resultsIndex < 0 ? (
                children
            ) : (
                <>
                    <ScrollRevealHeader>
                        {sections.slice(0, resultsIndex)}
                    </ScrollRevealHeader>
                    {sections.slice(resultsIndex)}
                </>
            )}
        </div>
    );
}
