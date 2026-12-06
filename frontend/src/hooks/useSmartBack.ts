import { useNavigate } from 'react-router-dom';

/**
 * Returns a back() function that uses browser history when available,
 * otherwise navigates to the given fallback route.
 */
export function useSmartBack(fallback: string) {
  const navigate = useNavigate();
  return () => {
    // `history.length` counts the whole tab, so on a page opened straight from
    // a link or a bookmark it is already > 1 and Back walked out of the app.
    // React Router stamps its own position on each entry it creates; index 0
    // means this page is the first one the app pushed, and there is nothing of
    // ours behind it.
    const idx = (window.history.state as { idx?: number } | null)?.idx;
    if (typeof idx === "number" ? idx > 0 : window.history.length > 1) {
      navigate(-1);
    } else {
      navigate(fallback, { replace: true });
    }
  };
}

export default useSmartBack;
