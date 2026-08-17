import {
    // Media, Video & Audio
    Camera,
    Video,
    Film,
    Clapperboard,
    Image,
    Mic,
    Headphones,
    Volume2,
    Radio,
    Music,
    Play,
    PlayCircle,
    Tv,
    MonitorPlay,
    Presentation,
    Podcast,
    Disc,

    // Design, UI & Creative
    Palette,
    Brush,
    PenTool,
    Figma,
    Layers,
    Layout,
    Component,
    Crop,
    Wand2,
    Eye,
    Shapes,

    // Coding & Developer Tools
    Code2,
    Terminal,
    Braces,
    Binary,
    Cpu,
    CircuitBoard,
    FileCode2,
    Database,
    Server,
    GitBranch,
    GitPullRequest,
    Bug,
    Cloud,
    ShieldCheck,
    Key,
    SquareTerminal,
    Boxes,
    Workflow,
    Globe,
    Zap,
    Laptop,

    // Learning, Science & Academics
    GraduationCap,
    BookOpen,
    Library,
    BrainCircuit,
    Atom,
    FlaskConical,
    Dna,
    Microscope,
    Calculator,
    Lightbulb,
    Compass,
    Telescope,

    // Business, Analytics & Growth
    BarChart3,
    LineChart,
    PieChart,
    TrendingUp,
    Target,
    Briefcase,
    Kanban,
    Clock,
    Coins,
    Rocket,

    // Gamification, Achievement & Badges
    Trophy,
    Award,
    Medal,
    Crown,
    Sparkles,
    Flame,
    Star,
    Gem,
    Flag,
    CheckCircle2,
} from 'lucide-react';

export const ICON_MAP = {
    // Media, Video & Audio
    camera: Camera,
    video: Video,
    film: Film,
    clapperboard: Clapperboard,
    image: Image,
    mic: Mic,
    headphones: Headphones,
    volume: Volume2,
    radio: Radio,
    music: Music,
    play: Play,
    playcircle: PlayCircle,
    tv: Tv,
    monitorplay: MonitorPlay,
    presentation: Presentation,
    podcast: Podcast,
    disc: Disc,

    // Design, UI & Creative
    palette: Palette,
    brush: Brush,
    pentool: PenTool,
    figma: Figma,
    layers: Layers,
    layout: Layout,
    component: Component,
    crop: Crop,
    wand: Wand2,
    eye: Eye,
    shapes: Shapes,

    // Coding & Developer Tools
    code: Code2,
    terminal: Terminal,
    braces: Braces,
    binary: Binary,
    cpu: Cpu,
    circuit: CircuitBoard,
    filecode: FileCode2,
    database: Database,
    server: Server,
    gitbranch: GitBranch,
    gitpullrequest: GitPullRequest,
    bug: Bug,
    cloud: Cloud,
    shieldcheck: ShieldCheck,
    key: Key,
    terminalsquare: SquareTerminal,
    boxes: Boxes,
    workflow: Workflow,
    globe: Globe,
    zap: Zap,
    laptop: Laptop,

    // Learning, Science & Academics
    graduationcap: GraduationCap,
    book: BookOpen,
    library: Library,
    brain: BrainCircuit,
    atom: Atom,
    flask: FlaskConical,
    dna: Dna,
    microscope: Microscope,
    calculator: Calculator,
    lightbulb: Lightbulb,
    compass: Compass,
    telescope: Telescope,

    // Business, Analytics & Growth
    barchart: BarChart3,
    linechart: LineChart,
    piechart: PieChart,
    trendingup: TrendingUp,
    target: Target,
    briefcase: Briefcase,
    kanban: Kanban,
    clock: Clock,
    coins: Coins,
    rocket: Rocket,

    // Gamification, Achievement & Badges
    trophy: Trophy,
    award: Award,
    medal: Medal,
    crown: Crown,
    sparkles: Sparkles,
    flame: Flame,
    star: Star,
    gem: Gem,
    flag: Flag,
    checkcircle: CheckCircle2,
};

export const ICON_KEYS = Object.keys(ICON_MAP);

export function getRandomIconKey() {
    const randomIndex = Math.floor(Math.random() * ICON_KEYS.length);
    return ICON_KEYS[randomIndex];
}

export function getConceptIconComponent(iconKey, concept, index = 0) {
    if (iconKey && ICON_MAP[iconKey]) {
        return ICON_MAP[iconKey];
    }

    // Heuristic lookup if iconKey is not specified or custom
    const title = (concept?.title || '').toLowerCase();
    const type = (concept?.type || '').toLowerCase();

    if (title.includes('code') || title.includes('script') || type.includes('code')) return Code2;
    if (title.includes('ai') || title.includes('logic') || title.includes('alg')) return BrainCircuit;
    if (title.includes('build') || title.includes('terminal') || title.includes('app')) return Terminal;
    if (title.includes('system') || title.includes('core') || title.includes('tech')) return Cpu;
    if (title.includes('data') || title.includes('binary')) return Binary;
    if (title.includes('design') || title.includes('layout') || title.includes('ui')) return Palette;
    if (title.includes('target') || title.includes('goal')) return Target;
    if (title.includes('camera') || title.includes('photo')) return Camera;
    if (title.includes('mic') || title.includes('audio') || title.includes('podcast')) return Mic;
    if (title.includes('video') || title.includes('movie') || title.includes('film')) return Video;
    if (title.includes('listen') || title.includes('music') || title.includes('headphones')) return Headphones;
    if (title.includes('play') || title.includes('watch') || title.includes('player')) return PlayCircle;
    if (title.includes('image') || title.includes('gallery') || title.includes('picture')) return Image;
    if (title.includes('science') || title.includes('lab') || title.includes('experiment')) return FlaskConical;
    if (title.includes('math') || title.includes('calc')) return Calculator;
    if (title.includes('chart') || title.includes('analytics') || title.includes('stat')) return BarChart3;
    if (title.includes('award') || title.includes('trophy') || title.includes('quiz')) return Trophy;

    const fallbackList = Object.values(ICON_MAP);
    return fallbackList[index % fallbackList.length];
}

export const emptyConceptForm = {
    title: '',
    emoji: '',
    description: '',
    type: '',
};

export const NAME_MAX = 50;
export const EMOJI_MAX = 20;
export const DESC_MAX = 500;
export const TYPE_MAX = 30;

export const CANVAS_WIDTH = 560;
export const NODE_RADIUS = 33;
export const VERTICAL_STEP = 175;
export const TOP_PADDING = 130;
export const BOTTOM_PADDING = 220;
export const MIN_CANVAS_WIDTH = 360;

function clamp(value, min, max) {
    return Math.min(Math.max(value, min), max);
}

function getLaneCount(canvasWidth) {
    if (canvasWidth >= 1180) return 4;
    if (canvasWidth >= 760) return 3;
    return 2;
}

export function getNodePosition(index, canvasWidth = CANVAS_WIDTH) {
    const width = Math.max(canvasWidth, MIN_CANVAS_WIDTH);
    const lanes = getLaneCount(width);
    const edgePadding = clamp(width * 0.16, 120, 260);
    const row = Math.floor(index / lanes);
    const column = index % lanes;
    const laneIndex = row % 2 === 0 ? column : lanes - 1 - column;
    const usableWidth = width - edgePadding * 2;
    const laneGap = lanes > 1 ? usableWidth / (lanes - 1) : 0;
    const verticalWave = [0, 46, 12, 54];

    return {
        x: edgePadding + laneIndex * laneGap,
        y: TOP_PADDING + row * VERTICAL_STEP + verticalWave[column % verticalWave.length],
    };
}

export function getCanvasHeight(count, canvasWidth = CANVAS_WIDTH) {
    const nodes = count + 1;
    const lanes = getLaneCount(Math.max(canvasWidth, MIN_CANVAS_WIDTH));
    const rows = Math.max(1, Math.ceil(nodes / lanes));

    return TOP_PADDING + rows * VERTICAL_STEP + BOTTOM_PADDING;
}

export function isNearLimit(current, max) {
    return current / max > 0.8;
}
