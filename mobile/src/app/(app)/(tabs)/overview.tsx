import { AreaDashboard } from '@/components/area-dashboard';
import { Spacing, TabBarInset } from '@/constants/theme';
import { homeUnitId } from '@/lib/roles';
import { useUser } from '@/lib/session';

/** Officers' and admins' landing tab: the rollup for their own LGA, state or the nation — or their unit on a custom hierarchy. */
export default function Overview() {
  const user = useUser();
  const { node } = user;
  const unitId = homeUnitId(user);
  if (unitId) return <AreaDashboard level="unit" id={unitId} bottomInset={TabBarInset + Spacing.four} />;
  const level = node.level === 'lga' || node.level === 'state' ? node.level : 'national';
  return <AreaDashboard level={level} id={level === 'national' ? null : node.id} bottomInset={TabBarInset + Spacing.four} />;
}
