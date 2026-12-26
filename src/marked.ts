/**
 * A part of ours marks what is around it, for example its dialog, as long as it is there: `<form ref={mark}>`. The styles then ask for `[role='dialog'][data-NAME]`.
 * With `[role='dialog']:has(.part) button` the browser works out the whole page again after every small change on it, also while no dialog is open.
 * The mark carries the direction of the part and stands before the first paint. The panel can draw its dialog again without losing it.
 */
export const marks = (name: `data-${string}`, around = "[role='dialog'], [role='alertdialog']") => {
    const inside = new Map<Element, number>();
    return (part: HTMLElement | null) => {
        const box = part?.closest(around);
        if (!part || !box) return;
        inside.set(box, (inside.get(box) ?? 0) + 1);
        box.setAttribute(name, part.dir);
        return () => {
            const left = inside.get(box)! - 1;
            if (left) return void inside.set(box, left);
            inside.delete(box);
            box.removeAttribute(name);
        };
    };
};

export const mark = marks('data-signin');
