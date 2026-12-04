import type { ReactNode } from 'react';

export type Root = {
  render(children: ReactNode): void;
  unmount(): void;
};
