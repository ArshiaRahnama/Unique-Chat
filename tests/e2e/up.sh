#!/bin/bash
S=/tmp/claude-0/-home-claude/df465dd7-36e6-5751-8229-223289b75ad1/scratchpad/t
pkill -f "fake_provider.py" 2>/dev/null; pkill -f "php -d display_errors=0" 2>/dev/null; sleep 0.4
rm -f $S/test.sqlite
cd $S
(setsid nohup python3 $S/fake_provider.py >/tmp/fp.log 2>&1 </dev/null &)
(setsid nohup php -d display_errors=0 -d log_errors=1 -d error_log=$S/php_err.log -S 127.0.0.1:8081 -t $S/app >/tmp/phpsrv.log 2>&1 </dev/null &)
sleep 1.3
curl -s -o /dev/null -w "auth.php %{http_code}\n" http://127.0.0.1:8081/auth.php
curl -s http://127.0.0.1:9101/log; echo
