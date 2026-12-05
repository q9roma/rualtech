type Fragment = { file: string; x: number; y: number; width: number; ratio: number };

// Keep the supplied compositions intact, but frame their full image bounds.
// The original 308 × 168 crop cut off negative x positions and tall objects.
function Scene({ fragments }: { fragments: Fragment[] }) {
    const left = Math.min(...fragments.map(fragment => fragment.x));
    const top = Math.min(...fragments.map(fragment => fragment.y));
    const right = Math.max(...fragments.map(fragment => fragment.x + fragment.width));
    const bottom = Math.max(...fragments.map(fragment => fragment.y + fragment.width / fragment.ratio));
    // A proportional inset survives every host size, including the compact menu.
    const inset = Math.max(right - left, bottom - top) * 0.05;
    const viewBox = `${left - inset} ${top - inset} ${right - left + inset * 2} ${bottom - top + inset * 2}`;

    return <svg viewBox={viewBox} preserveAspectRatio="xMidYMid meet" className="storefront-task-scene" style={{ filter: 'none' }} aria-hidden="true" focusable="false">
        {fragments.map(fragment => <image key={fragment.file} href={`/images/illustrations-20261125-v1/collections/img/${fragment.file}@2x.png`} x={fragment.x} y={fragment.y} width={fragment.width} height={fragment.width / fragment.ratio} />)}
    </svg>;
}

export function WorkplaceScene() {
    return <Scene fragments={[
        { file: '01-workplace-keyboard', x: -118.7, y: 39.2, width: 339.2, ratio: 1134 / 498 },
        { file: '01-workplace-mouse', x: 201.8, y: 42.4, width: 97.8, ratio: 402 / 634 },
    ]} />;
}
export function HomeScene() {
    return <Scene fragments={[
        { file: '02-home-headphones', x: 13, y: 46.4, width: 174.7, ratio: 1016 / 812 },
        { file: '02-home-mug', x: 180.7, y: 45.5, width: 115.2, ratio: 617 / 526 },
    ]} />;
}
export function MeetingScene() {
    return <Scene fragments={[
        { file: '03-meeting-videobar', x: -111.9, y: 58.6, width: 369.6, ratio: 968 / 280 },
        { file: '03-meeting-clicker', x: 233.4, y: 66.1, width: 66.5, ratio: 268 / 552 },
    ]} />;
}
export function NetworkScene() {
    return <Scene fragments={[{ file: '04-network-switch', x: 38.8, y: 42.7, width: 230.5, ratio: 1 }]} />;
}
