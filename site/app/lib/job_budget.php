<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Pace cooperative CLI jobs by process user + system CPU time. This is a long-run
 * target for this process. Only the host can limit all account processes together.
 */
final class JobBudget {
  private int $wallStart;
  private float $cpuStart;
  private float $lastCpu;
  public function __construct(private float $fraction = 0.03) {
    if (!function_exists('getrusage') || $fraction <= 0 || $fraction > .05)
      throw new RuntimeException('Для контроля нагрузки нужен getrusage и целевая доля не выше 5%.');
    $this->wallStart = hrtime(true);
    $this->cpuStart = $this->lastCpu = self::cpu();
  }
  private static function cpu(): float {
    $r = getrusage();
    if (!isset($r['ru_utime.tv_usec'], $r['ru_stime.tv_usec'])) throw new RuntimeException('Недоступно время CPU.');
    return $r['ru_utime.tv_sec'] + $r['ru_stime.tv_sec'] + ($r['ru_utime.tv_usec'] + $r['ru_stime.tv_usec']) / 1e6;
  }
  public function wall(): float { return (hrtime(true) - $this->wallStart) / 1e9; }
  public function used(): float { return self::cpu() - $this->cpuStart; }
  public function __invoke(bool $finish = false): void {
    $cpu = self::cpu();
    if (!$finish && $cpu - $this->lastCpu < 0.012) return;
    $this->lastCpu = $cpu;
    // Never sleep with an open write transaction. Callers checkpoint between batches.
    $until = ($cpu - $this->cpuStart) / $this->fraction;
    while (($delay = $until - $this->wall()) > .001) usleep((int)(min(.5, $delay) * 1e6));
  }
}

/** Hold one lock for the lifetime of a CPU-intensive CLI job, including the final pause. */
function market_job_begin(int $waitSeconds=0): bool {
  $guard = fopen(cfg('data_dir').'/market-jobs.lock', 'c');
  if (!$guard) throw new RuntimeException('Не удалось создать блокировку фоновых задач.');
  // Status polls may coincide with another scheduler entry every time.
  // Wait without holding a DB connection or spinning. Never overlap workers.
  $deadline=hrtime(true)+min(60,max(0,$waitSeconds))*1000000000;
  while (!flock($guard, LOCK_EX | LOCK_NB,$busy)) {
    if (!$busy || hrtime(true)>=$deadline) { fclose($guard); return false; }
    usleep(500000);
  }
  $budget = $GLOBALS['avtom_budget'] = new JobBudget();
  register_shutdown_function(static function () use ($guard, $budget) {
    $budget(true);
    if (in_array('--metrics', $_SERVER['argv'] ?? [], true)) {
      fprintf(STDERR, "CPU %.3fs / %.2fs, RAM %.1f MiB\n", $budget->used(), $budget->wall(), memory_get_peak_usage(true)/1048576);
    }
    fclose($guard);
  });
  return true;
}
