const tileColors = [
    'bg-[#262626] text-[#f5f5f5]',
    'bg-[#171717] text-[#e5e5e5]',
    'bg-[#1f1f1f] text-[#d4d4d4]',
    'bg-[#141414] text-[#c4c4c4]',
    'bg-[#1a1a1a] text-[#a3a3a3]',
];

export function workspaceTileColor(id: number): string {
    return tileColors[id % tileColors.length] ?? '';
}

export function workspaceInitial(name: string): string {
    return name.trim().charAt(0).toUpperCase() || '?';
}
