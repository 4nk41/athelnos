export const bloom =
    'radial-gradient(120% 85% at 50% -5%, #121212 0%, #0a0a0a 32%, #000000 68%, #000000 100%)';

export const grain = `url("data:image/svg+xml,${encodeURIComponent(
    '<svg xmlns="http://www.w3.org/2000/svg" width="240" height="240"><filter id="n"><feTurbulence type="fractalNoise" baseFrequency="0.85" numOctaves="3" stitchTiles="stitch"/><feColorMatrix values="0 0 0 0 0.5 0 0 0 0 0.5 0 0 0 0 0.5 0 0 0 9 -3.6"/></filter><rect width="100%" height="100%" filter="url(#n)"/></svg>',
)}")`;
