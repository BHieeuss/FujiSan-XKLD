import { assignJobOrderDisplayNumbers, JobOrder } from './job-order.model';

function makeOrder(partial: Partial<JobOrder> & Pick<JobOrder, 'id' | 'status'>): JobOrder {
  return {
    category: 'thuc-tap-sinh',
    imageUrl: 'assets/images/jobs/job-thuc-pham.jpg',
    description: 'Mô tả đơn hàng',
    isFeatured: false,
    createdAt: '2026-10-15 08:30:00',
    updatedAt: '2026-10-15 08:30:00',
    ...partial,
  };
}

describe('assignJobOrderDisplayNumbers', () => {
  it('assigns 1, 2, 3... to published orders from newest publishedAt to oldest and skips drafts', () => {
    const orders: JobOrder[] = [
      makeOrder({
        id: 'old-pub',
        status: 'published',
        createdAt: '2026-10-10 08:00:00',
        publishedAt: '2026-10-10 08:00:00',
      }),
      makeOrder({
        id: 'draft-1',
        status: 'draft',
        createdAt: '2026-11-20 08:00:00',
      }),
      makeOrder({
        id: 'newest-pub',
        status: 'published',
        createdAt: '2026-11-01 08:00:00',
        publishedAt: '2026-11-15 09:00:00',
      }),
      makeOrder({
        id: 'mid-pub',
        status: 'published',
        createdAt: '2026-10-25 10:00:00',
        publishedAt: '2026-10-25 10:00:00',
      }),
    ];

    const numbered = assignJobOrderDisplayNumbers(orders);
    const byId = new Map(numbered.map((o) => [o.id, o]));

    expect(byId.get('newest-pub')?.displayNumber).toBe(1);
    expect(byId.get('mid-pub')?.displayNumber).toBe(2);
    expect(byId.get('old-pub')?.displayNumber).toBe(3);
    expect(byId.get('draft-1')?.displayNumber).toBeNull();
  });

  it('re-numbers remaining published orders continuously after deleting #2', () => {
    const initial: JobOrder[] = [
      makeOrder({ id: 'a', status: 'published', publishedAt: '2026-11-03 10:00:00' }),
      makeOrder({ id: 'b', status: 'published', publishedAt: '2026-11-02 10:00:00' }),
      makeOrder({ id: 'c', status: 'published', publishedAt: '2026-11-01 10:00:00' }),
    ];

    const remaining = initial.filter((o) => o.id !== 'b');
    const renumbered = assignJobOrderDisplayNumbers(remaining);
    const byId = new Map(renumbered.map((o) => [o.id, o]));

    expect(byId.get('a')?.displayNumber).toBe(1);
    expect(byId.get('c')?.displayNumber).toBe(2);
  });

  it('breaks same-second ties using existing displayNumber first', () => {
    const sameSecond = '2026-12-01 12:00:00';
    const orders: JobOrder[] = [
      makeOrder({ id: 'older-same-sec', status: 'published', publishedAt: sameSecond, displayNumber: 1 }),
      makeOrder({ id: 'just-published', status: 'published', publishedAt: sameSecond, displayNumber: 0 }),
    ];

    const numbered = assignJobOrderDisplayNumbers(orders);
    const byId = new Map(numbered.map((o) => [o.id, o]));

    expect(byId.get('just-published')?.displayNumber).toBe(1);
    expect(byId.get('older-same-sec')?.displayNumber).toBe(2);
  });
});
