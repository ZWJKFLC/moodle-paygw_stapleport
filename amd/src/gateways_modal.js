define(['core/config'], function(cfg) {
    return {
        process: function(component, area, item) {
            if (component !== 'enrol_fee' || area !== 'fee') {
                return Promise.reject(new Error('Only course enrolment is supported.'));
            }
            const form = document.createElement('form');
            form.method = 'post';
            form.action = cfg.wwwroot + '/payment/gateway/stapleport/pay.php';
            for (const [name, value] of Object.entries({sp_order:item, sesskey:cfg.sesskey})) {
                const input = document.createElement('input');
                input.name = name;
                input.type = 'hidden';
                input.value = value;
                form.appendChild(input);
            }
            document.body.appendChild(form);
            form.submit();
            return new Promise(function() {});
        }
    };
});
