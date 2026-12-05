import { useEffect, useRef } from 'react';

export function AnimatedLogo({ className = '', bannerFrame = false }: { className?: string; bannerFrame?: boolean }) {
    const mark = useRef<HTMLSpanElement>(null);
    useEffect(() => {
        const element = mark.current;
        if (!element) return;
        const host = element.closest('a') ?? element;
        const motion = window.matchMedia('(prefers-reduced-motion: reduce)');
        const hover = window.matchMedia('(hover: hover) and (pointer: fine)');
        const reset = () => {
            element.dataset.active = 'false';
            for (const property of ['--logo-rx', '--logo-ry', '--logo-px', '--logo-py']) element.style.removeProperty(property);
        };
        const move = (event: PointerEvent) => {
            if (event.pointerType === 'touch' || !hover.matches || motion.matches) return;
            const bounds = host.getBoundingClientRect();
            const x = Math.max(-.5, Math.min(.5, (event.clientX - bounds.left) / bounds.width - .5));
            const y = Math.max(-.5, Math.min(.5, (event.clientY - bounds.top) / bounds.height - .5));
            element.dataset.active = 'true';
            element.style.setProperty('--logo-rx', (-y * 32).toFixed(1) + 'deg');
            element.style.setProperty('--logo-ry', (x * 32).toFixed(1) + 'deg');
            element.style.setProperty('--logo-px', x.toFixed(3));
            element.style.setProperty('--logo-py', y.toFixed(3));
        };
        const focus = () => { if (host.matches(':focus-visible')) element.dataset.active = 'true'; };
        host.addEventListener('pointermove', move);
        host.addEventListener('pointerleave', reset);
        host.addEventListener('pointercancel', reset);
        host.addEventListener('focusin', focus);
        host.addEventListener('focusout', reset);
        motion.addEventListener('change', reset);
        hover.addEventListener('change', reset);
        return () => {
            host.removeEventListener('pointermove', move); host.removeEventListener('pointerleave', reset); host.removeEventListener('pointercancel', reset);
            host.removeEventListener('focusin', focus); host.removeEventListener('focusout', reset);
            motion.removeEventListener('change', reset); hover.removeEventListener('change', reset);
        };
    }, []);
    return <span ref={mark} className={`storefront-parallax-mark ${className}`} style={{ aspectRatio: bannerFrame ? '457 / 402' : '1', ...(!className ? { width: 48, height: 48 } : {}) }} aria-hidden="true">
        <svg className="storefront-parallax-logo" viewBox={bannerFrame ? '1.1293 3.5798 46.157 40.602' : '0 0 48 48'} fill="currentColor" xmlns="http://www.w3.org/2000/svg" focusable="false">
    <path d="M34.1684 3.6C37.7451 3.6 40.8572 6.13617 41.5746 9.64219L41.5957 9.84375V10.4004H39.5648V9.95508C38.999 7.43937 36.7454 5.63096 34.159 5.63086H8.75742C5.70618 5.631 3.22031 8.11669 3.22031 11.168V36.5684C3.22031 39.6196 5.70618 42.1053 8.75742 42.1055H34.159C37.2102 42.1053 39.6961 39.6196 39.6961 36.5684V25.8187H41.727V36.5684C41.727 40.7412 38.3318 44.1362 34.159 44.1363H8.76797C4.59508 44.1363 1.2 40.7412 1.2 36.5684V11.168C1.2 6.99508 4.59508 3.6 8.76797 3.6H34.1684Z"/>
    <g className="storefront-logo-text">
      <path fillRule="evenodd" d="M21.7922 23.6156H18.4676L17.6285 21.2918H11.748L10.8797 23.6156H7.5457L12.8496 9.89531H16.507L21.7922 23.6156ZM12.5461 18.7148H16.8305L14.6883 12.8145L12.5461 18.7148Z"/>
      <path d="M31.2891 23.6262H28.8234V15.8461H26.7223L26.6414 16.7555C26.5404 17.8567 26.3792 18.8369 26.1469 19.6957C25.9145 20.5646 25.6211 21.2919 25.2574 21.9082C24.9038 22.5144 24.4889 22.8583 24.0141 23.1715C23.7513 23.3433 23.2966 23.6262 22.7109 23.6262L21.7922 21.3117C22.1355 21.1905 22.428 20.9883 22.6805 20.7258C22.923 20.4631 23.1357 20.0993 23.3074 19.6547C23.4791 19.2102 23.6201 18.6645 23.7211 18.0281C23.8221 17.3917 23.8928 16.6442 23.9332 15.7957L24.0352 13.5316H31.2891V23.6262Z"/>
      <path d="M15.7289 28.132H12.9504V35.7809H10.3242V28.132H7.5457V25.8492H15.7289V28.132Z"/>
      <path fillRule="evenodd" d="M21.266 25.5961C24.287 25.5961 26.2476 27.8189 26.2477 31.0723V31.6488H18.8613C19.0232 32.9014 20.0337 33.9515 21.7207 33.9516C23.408 33.9516 23.742 33.5777 24.3785 32.9613L25.5305 34.6488C24.5403 35.5581 22.9841 36.0234 21.4383 36.0234C18.4172 36.0234 16.1332 33.9819 16.1332 30.7992H16.1238C16.124 27.9199 18.2452 25.5962 21.266 25.5961ZM21.266 27.6773C19.6395 27.6775 18.9427 28.8903 18.8215 29.8805H23.7211C23.6605 28.9307 23.0042 27.6774 21.2766 27.6773H21.266Z"/>
      <path d="M31.4109 28.8996L33.4512 25.8387H36.3715L33.0375 30.6785L36.5941 35.7809H33.6738L31.4109 32.4258L29.127 35.7809H26.2277L29.7434 30.6785L26.4293 25.8387H29.3496L31.4109 28.8996Z"/>
    </g>
    <path className="storefront-logo-cursor" d="M36.109 11.0168C36.0888 10.6936 36.4522 10.4908 36.7148 10.6723L47.0215 17.816C47.3546 17.9879 47.3842 18.4429 47.0004 18.5742L43.1508 19.4836L43.1414 19.473L46.2223 24.2215C46.3233 24.3831 46.2829 24.5959 46.1414 24.7172C45.6162 25.0304 45.1006 25.4349 44.5652 25.7379C44.323 25.8689 44.1307 25.8388 43.9793 25.6066L41.0297 20.8172C41.0095 20.8172 41.0093 20.817 40.9992 20.8371C40.979 20.8573 40.9386 20.9083 40.9184 20.9285C40.1303 21.8782 39.4025 22.8785 38.6145 23.8383C38.4023 24.0804 38.0085 23.9694 37.9477 23.6566L36.109 11.0168Z"/>
  </svg>
    </span>;
}
