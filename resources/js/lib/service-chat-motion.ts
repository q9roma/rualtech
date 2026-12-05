// Public support demo: spring stiffness 400, damping 30, mass 1.
// Sample the analytical response for native WAAPI, without a motion dependency.
export const serviceChatMotion = { duration: 600, easing: 'linear' };
export function serviceChatFrames(distance: number, entering = false): Keyframe[] {
    return Array.from({ length: 61 }, (_, index) => {
        const time = index / 100;
        const frequency = Math.sqrt(400 - 15 * 15);
        const remaining = index === 60 ? 0 : Math.exp(-15 * time)
            * (Math.cos(frequency * time) + 15 / frequency * Math.sin(frequency * time));
        return {
            offset: index / 60,
            transform: `translateY(${distance * remaining}px) scale(${entering ? 1 - .05 * remaining : 1})`,
            ...(entering ? { opacity: Math.min(1, Math.max(0, 1 - remaining)) } : {}),
        };
    });
}
