/** Never answered, emptied again and an empty list are all "no answer". */
const isBlank = (value: unknown) => value === undefined || value === null || value === '' || (Array.isArray(value) && value.length === 0);

/** Whether an edit of a record holds anything that closing it would lose. */
export function answersChanged(saved: unknown, edited: Record<string, unknown>): boolean {
  const before = (saved && typeof saved === 'object' && !Array.isArray(saved) ? saved : {}) as Record<string, unknown>;
  return [...new Set([...Object.keys(before), ...Object.keys(edited)])].some((id) => {
    if (isBlank(before[id]) || isBlank(edited[id])) return isBlank(before[id]) !== isBlank(edited[id]);
    return before[id] !== edited[id] && JSON.stringify(before[id]) !== JSON.stringify(edited[id]);
  });
}
