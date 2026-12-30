export type ScrollRevealState = { position: number; revealed: boolean };

export function scrollRevealState(
    previous: ScrollRevealState,
    scrollPosition: number,
): ScrollRevealState {
    const position = Math.max(0, scrollPosition);
    if (position <= 12) {
        return { position, revealed: true };
    }
    if (Math.abs(position - previous.position) < 10) {
        return previous;
    }
    return { position, revealed: position < previous.position };
}
