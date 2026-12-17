        </div>
    </main>
</div>
<?php if (ob_get_level()) ob_end_flush(); ?>
<script>
    // Web Cron fallback for users who haven't configured CLI cron
    // Pings the resumer and scheduler in the background every 2 minutes while the dashboard is open.
    // By initiating requests from the client browser, this bypasses server firewall loopback blocks.
    (function() {
        function cronPost(url) {
            return fetch(url, {method:'POST', headers:{Accept:'application/json'}, body:new URLSearchParams({csrf_token:'<?= csrfToken() ?>'})});
        }
        function runWebCron() {
            cronPost('/portal/web_cron_trigger.php')
                .then(r => r.json())
                .then(data => {
                    if (data && data.resume_ids) {
                        data.resume_ids.forEach(id => {
                            cronPost('/portal/send_worker.php?resume=1&campaign_id=' + id).catch(()=>'');
                        });
                    }
                }).catch(()=>'');
            
            // Also ping schedule checker natively via HTTP since it just runs a short check
            cronPost('/portal/schedule_checker.php').catch(()=>'');
        }

        let lastCron = localStorage.getItem('mv_last_cron');
        let now = Math.floor(Date.now() / 1000);
        if (!lastCron || (now - parseInt(lastCron)) > 120) {
            localStorage.setItem('mv_last_cron', now.toString());
            runWebCron();
        }
        
        setInterval(function() {
            runWebCron();
            localStorage.setItem('mv_last_cron', Math.floor(Date.now() / 1000).toString());
        }, 120000);
    })();
</script>
</body>
</html>
