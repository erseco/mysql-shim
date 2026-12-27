/* PHP-WASM web omits these libc exports. Use the same compiler's implementation. */
#include "/root/emsdk/upstream/emscripten/system/lib/libc/musl/src/string/strlcpy.c"
#include "/root/emsdk/upstream/emscripten/system/lib/libc/musl/src/stdlib/atoll.c"
#include <time.h>
#include <unistd.h>
#include "unsigned.inc"
#include "pid.inc"
/* The compiler lowers an overflow check in strtoull to this builtin. */
#include "/root/emsdk/upstream/emscripten/system/lib/compiler-rt/lib/builtins/multi3.c"

/* The web build uses Emscripten's process ID. Node ships its own mysqlnd. */
pid_t getpid(void)
{
    return g_pid;
}

/* Match the non-reentrant interfaces expected by mysqlnd using the exports
 * in the single-threaded web runtime. Never pass these buffers to SQLite. */
struct tm *localtime(const time_t *stamp)
{
    static struct tm result;
    return localtime_r(stamp, &result);
}

char *strerror(int err)
{
    static char buffer[256];
    if (strerror_r(err, buffer, sizeof(buffer))) {
        return "Unknown error";
    }
    return buffer;
}
