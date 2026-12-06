import type { ReactNode } from 'react';
import { BackButton } from '@/components/shared/BackButton';

interface DetailPageHeaderProps {
  backFallback: string;
  title: string;
  subtitle?: string;
  loading?: boolean;
  badges?: ReactNode;
  actions?: ReactNode;
}

export function DetailPageHeader({
  backFallback,
  title,
  subtitle,
  loading,
  badges,
  actions,
}: DetailPageHeaderProps) {
  return (
    <div className="flex items-center gap-3 flex-wrap">
      <BackButton fallback={backFallback} />
      <div className="min-w-0">
        {loading ? (
          // The page's own panels show the loader; the title just keeps its space.
          <div className="h-12 w-48" aria-hidden="true" />
        ) : (
          <>
            <h1 className="text-2xl font-bold text-foreground">{title}</h1>
            {subtitle && (
              <p className="text-sm text-muted-foreground">{subtitle}</p>
            )}
          </>
        )}
      </div>
      {badges && <div className="flex items-center gap-2 flex-wrap">{badges}</div>}
      {actions && <div className="ml-auto flex items-center gap-2">{actions}</div>}
    </div>
  );
}

export default DetailPageHeader;
