import { createElement } from '@wordpress/element';
import { t } from '../shared/api';

type EditorRuntime = {
  wp: {
    blocks: { registerBlockType(name: string, options: object): void };
    blockEditor: { useBlockProps(): Record<string, unknown> };
  };
};

const { blocks, blockEditor } = (globalThis as unknown as EditorRuntime).wp;

blocks.registerBlockType('appointbridge/booking', {
  title: t('AppointBridge Booking'),
  description: t('Let visitors request an appointment using your AppointBridge catalog and schedule.'),
  edit() {
    return createElement('section', {
      ...blockEditor.useBlockProps(),
      style: { background: '#f1f5f9', border: '1px solid #c6d2e2', borderRadius: '8px', padding: '24px' },
    }, createElement('strong', null, t('AppointBridge Booking')),
    createElement('p', null, t('Visitors can request an appointment here. Configure services, staff and business settings in AppointBridge.')));
  },
  save: () => null,
});
