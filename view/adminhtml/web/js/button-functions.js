require([
    'jquery',
    'Magento_Ui/js/modal/modal',
    'loader'
], function ($, modal) {

    /**
     * Response data is text, never markup: log lines come from the server as-is
     */
    function escapeHtml(value) {
        return String(value == null ? '' : value).replace(/[&<>"']/g, (char) => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
        })[char]);
    }

    /**
     * @param{String} modalSelector - modal css selector.
     * @param{Object} options - modal options.
     */
    function initModal(modalSelector, options) {
        var $resultModal = $(modalSelector);

        if (!$resultModal.length) return;

        var popup = modal(options, $resultModal);
        $resultModal.loader({texts: ''});
    }

    var successHandlers = {
        /**
         * @param{Object[]} result - Ajax request response data.
         * @param{Object} $container - jQuery container element.
         */
        debug: function (result, $container) {

            if (Array.isArray(result)) {

                var lisHtml = result.map(function (err) {
                    return '<li class="tradetracker-result_debug-item"><strong>' + escapeHtml(err.date) + '</strong><p>' + escapeHtml(err.msg) + '</p></li>';
                }).join('');

                $container.find('.result').empty().append('<ul>' + lisHtml + '</ul>');
            } else {

                $container.find('.result').empty().append(result);
            }
        },

        /**
         * @param{Object[]} result - Ajax request response data.
         * @param{Object} $container - jQuery container element.
         */
        error: function (result, $container) {

            if (Array.isArray(result)) {

                var lisHtml = result.map(function (err) {
                    return '<li class="tradetracker-result_error-item"><strong>' + escapeHtml(err.date) + '</strong><p>' + escapeHtml(err.msg) + '</p></li>';
                }).join('');

                $container.find('.result').empty().append('<ul>' + lisHtml + '</ul>');
            } else {

                $container.find('.result').empty().append(result);
            }
        },
    }

    // init debug modal
    $(() => {
        initModal('#tradetracker-result_debug-modal', {
            type: 'popup',
            responsive: true,
            innerScroll: true,
            title: $.mage.__('last 100 debug log lines'),
            buttons: [
                {
                    text: $.mage.__('download as .txt file'),
                    class: 'tradetracker-button__download tradetracker-icon__download-alt',
                    click: function () {

                        var elText = document.getElementById('tradetracker-result_debug').innerText || '';
                        var link = document.createElement('a');

                        link.setAttribute('download', 'debug-log.txt');
                        link.setAttribute('href', 'data:text/plain;charset=utf-8,' + encodeURIComponent(elText));
                        link.click();
                    },
                },
                {
                    text: $.mage.__('ok'),
                    class: '',
                    click: function () {
                        this.closeModal();
                    },
                }
            ]
        });

        // init error modal
        initModal('#tradetracker-result_error-modal', {
            type: 'popup',
            responsive: true,
            innerScroll: true,
            title: $.mage.__('last 100 error log records'),
            buttons: [
                {
                    text: $.mage.__('download as .txt file'),
                    class: 'tradetracker-button__download tradetracker-icon__download-alt',
                    click: function () {

                        var elText = document.getElementById('tradetracker-result_error').innerText || '';
                        var link = document.createElement('a');

                        link.setAttribute('download', 'error-log.txt');
                        link.setAttribute('href', 'data:text/plain;charset=utf-8,' + encodeURIComponent(elText));
                        link.click();
                    },
                },
                {
                    text: $.mage.__('ok'),
                    class: '',
                    click: function () {
                        this.closeModal();
                    },
                }
            ]
        });

    });

    /**
     * Ajax request event
     */
    $(document).on('click', '[id^=tradetracker-button]', function () {
        var actionName = this.id.split('_')[1];
        var $modal = $('#tradetracker-result_' + actionName + '-modal');
        var $result = $('#tradetracker-result_' + actionName);

        $modal.modal('openModal').loader('show');

        $result.hide();

        new Ajax.Request($modal.data('tradetracker-endpoind-url'), {
            loaderArea: false,
            asynchronous: true,
            onSuccess: function (response) {

                if (response.status > 200) {
                    var result = response.statusText;
                } else {
                    successHandlers[actionName](response.responseJSON.result || response.responseJSON, $result);

                    $result.fadeIn();
                    $modal.loader('hide');
                }
            }
        });
    });
});
