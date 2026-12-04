import type { ElementType } from 'react';
import { createElement, Fragment } from './element';

export { Fragment };

export function jsx(type: ElementType, props: Record<string, unknown>, key?: string) {
  return createElement(type, key === undefined ? props : { ...props, key });
}

export const jsxs = jsx;
