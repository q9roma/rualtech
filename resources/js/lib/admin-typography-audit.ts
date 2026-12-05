/** Development/browser audit. No network or product mutations; run on the rendered surface. */
export function auditAdminTypography(root: HTMLElement) {
    const roles: Record<string, [string, string, string, string]> = {
        title: ['var(--admin-text-title)', '28px', '600', 'var(--foreground)'],
        'panel-title': ['var(--admin-text-dialog)', '24px', '600', 'var(--foreground)'],
        heading: ['var(--admin-text-body)', '20px', '500', 'var(--foreground)'],
        action: ['var(--admin-text-body)', '20px', '500', 'var(--foreground)'],
        body: ['var(--admin-text-body)', '20px', '400', 'var(--foreground)'],
        prose: ['var(--admin-text-body)', '20px', '400', 'var(--admin-text-prose-color)'],
        meta: ['var(--admin-text-caption)', '18px', '400', 'var(--muted-foreground)'],
    };
    const readings = Array.from(root.querySelectorAll<HTMLElement>('[data-admin-text]'))
        .filter(element => element.getClientRects().length > 0)
        .map(element => {
            const role = element.dataset.adminText!;
            const expected = roles[role];
            const actual = getComputedStyle(element);
            const errors: string[] = [];
            if (!expected) errors.push('Unknown role');
            else {
                const probe = document.createElement('span');
                Object.assign(probe.style, { position: 'absolute', visibility: 'hidden', fontSize: expected[0], lineHeight: expected[1], fontWeight: expected[2], color: expected[3] });
                (element.parentElement ?? root).append(probe);
                const reference = getComputedStyle(probe);
                for (const property of ['fontSize', 'lineHeight', 'fontWeight', 'color'] as const)
                    if (actual[property] !== reference[property]) errors.push(`${property}: ${actual[property]} ≠ ${reference[property]}`);
                probe.remove();
            }
            if (element.clientWidth > 0 && element.scrollWidth > element.clientWidth + 1) errors.push('Horizontal overflow');
            return { role, text: element.textContent?.slice(0, 80), fontSize: actual.fontSize, lineHeight: actual.lineHeight, fontWeight: actual.fontWeight, color: actual.color, errors };
        });
    const controls = Array.from(root.querySelectorAll<HTMLElement>('.specification-selectable-row')).map(row => {
        const checkbox = row.querySelector<HTMLElement>('[data-slot="checkbox"]')?.getBoundingClientRect();
        const details = row.querySelector<HTMLElement>('.specification-details-trigger')?.getBoundingClientRect();
        return { aligned: !!checkbox && !!details && Math.abs(checkbox.y + checkbox.height / 2 - details.y - details.height / 2) <= 1,
            hitArea: !!details && details.width >= 44 && details.height >= 44 };
    });
    const overflow = root.clientWidth > 0 && root.scrollWidth > root.clientWidth + 1;
    return { passed: readings.length > 0 && !overflow && readings.every(row => !row.errors.length) && controls.every(row => row.aligned && row.hitArea), readings, controls, overflow };
}
