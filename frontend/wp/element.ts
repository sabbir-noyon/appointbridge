import type * as React from 'react';
import type { Root } from './root';

const element = (globalThis as typeof globalThis & { wp: { element: typeof React & {
  createRoot: (container: Element) => Root;
} } }).wp.element;

export const {
  createRoot, createElement, Fragment, useState, useEffect, useMemo, useRef, useId, useCallback,
} = element;
export type { FormEvent, ReactNode, ChangeEvent, KeyboardEvent, MouseEvent } from 'react';
