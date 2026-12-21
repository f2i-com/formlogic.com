import {
  BriefcaseBusiness, CalendarDays, Camera, CarFront, Dumbbell, Factory, GraduationCap,
  Hammer, HandHeart, HardHat, HeartPulse, House, Layers3, Leaf, type LucideIcon, Monitor,
  Package, PawPrint, Pickaxe, Plane, Scissors, ShoppingBag, Sprout, Store, Truck, Users, Utensils,
} from 'lucide-react';

const symbols: Record<string, LucideIcon> = {
  'equipment-hire': Package, trades: Hammer, construction: HardHat, freight: Truck, automotive: CarFront,
  property: House, travel: Plane, hospitality: Utensils, retail: ShoppingBag, manufacturing: Factory,
  agriculture: Sprout, mining: Pickaxe, environment: Leaf, 'animal-care': PawPrint, health: HeartPulse,
  'personal-care': Scissors, education: GraduationCap, sport: Dumbbell, community: HandHeart, events: CalendarDays,
  creative: Camera, technology: Monitor, 'professional-services': BriefcaseBusiness, staffing: Users, 'small-business': Store,
};

export function IndustrySymbol({ slug }: { slug: string }) {
  const Symbol = symbols[slug] ?? Layers3;
  return <span className="su-icon"><Symbol size={19} aria-hidden="true"/></span>;
}
