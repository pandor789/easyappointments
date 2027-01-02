/* ----------------------------------------------------------------------------
 * Easy!Appointments - Online Appointment Scheduler
 *
 * @package     EasyAppointments
 * @author      A.Tselegidis <alextselegidis@gmail.com>
 * @copyright   Copyright (c) Alex Tselegidis
 * @license     https://opensource.org/licenses/GPL-3.0 - GPLv3
 * @link        https://easyappointments.org
 * @since       v1.5.0
 * ---------------------------------------------------------------------------- */

/**
 * Appointments modal component.
 *
 * This module implements the appointments modal functionality.
 *
 * Old Name: BackendCalendarAppointmentsModal
 */
App.Components.AppointmentsModal = (function () {
    const $appointmentsModal = $('#appointments-modal');
    const $startDatetime = $('#start-datetime');
    const $endDatetime = $('#end-datetime');
    const $filterExistingCustomers = $('#filter-existing-customers');
    const $customerId = $('#customer-id');
    const $firstName = $('#first-name');
    const $lastName = $('#last-name');
    const $email = $('#email');
    const $phoneNumber = $('#phone-number');
    const $address = $('#address');
    const $city = $('#city');
    const $zipCode = $('#zip-code');
    const $language = $('#language');
    const $timezone = $('#timezone');
    const $customerNotes = $('#customer-notes');
    const $selectCustomer = $('#select-customer');
    const $saveAppointment = $('#save-appointment');
    const $appointmentId = $('#appointment-id');
    const $appointmentLocation = $('#appointment-location');
    const $appointmentMeetingLink = $('#appointment-meeting-link');
    const $appointmentStatus = $('#appointment-status');
    const $appointmentColor = $('#appointment-color');
    const $appointmentNotes = $('#appointment-notes');
    const $reloadAppointments = $('#reload-appointments');
    const $selectFilterItem = $('#select-filter-item');
    const $selectService = $('#select-service');
    const $selectProvider = $('#select-provider');
    const $insertAppointment = $('#insert-appointment');
    const $existingCustomersList = $('#existing-customers-list');
    const $newCustomer = $('#new-customer');
    const $customField1 = $('#custom-field-1');
    const $customField2 = $('#custom-field-2');
    const $customField3 = $('#custom-field-3');
    const $customField4 = $('#custom-field-4');
    const $customField5 = $('#custom-field-5');

    const moment = window.moment;

    /**
     * Update the displayed timezone.
     */
    function updateTimezone() {
        const providerId = $selectProvider.val();

        const provider = vars('available_providers').find(
            (availableProvider) => Number(availableProvider.id) === Number(providerId),
        );

        if (provider && provider.timezone) {
            $('.provider-timezone').text(vars('timezones')[provider.timezone]);
        }
    }

    /**
     * Add the component event listeners.
     */
    // A deletion through any calendar control uses the verified notification path.
    function cancelAppointment(id, done, control = null) {
        if (!Number.isInteger(Number(id)) || Number(id) <= 0 ||
            !vars('privileges')?.appointments?.delete) return;
        const fr = lang('delete') === 'Supprimer';
        const question = fr
            ? 'Annuler définitivement ce rendez-vous et notifier le client et l’organisateur selon leurs préférences ?'
            : 'Cancel this appointment and notify the customer and provider according to their notification settings?';
        if (!window.confirm(question)) return;
        if (control) $(control).prop('disabled', true);
        App.Http.Calendar.deleteAppointment(Number(id), '', true)
            .done(response => {
                if (response?.success) {
                    if (done) done();
                    App.Layouts.Backend.displayNotification(fr
                        ? 'Annulation enregistrée. Notifications en traitement.'
                        : 'Cancellation recorded. Notifications are being processed.');
                }
            }).always(() => { if (control) $(control).prop('disabled', false); });
    }

    const mailText = (fr,en) => lang('delete') === 'Supprimer' ? fr : en;
    function deliveryLabel(state) {
        const labels = {
            none:['Aucune trace','No record'], paused:['File en pause','Queue paused'],
            profile:['Relais à configurer','Configure relay'], waiting:['En attente','Waiting'],
            verified:['En attente d’envoi','Queued'], sending:['Envoi en cours','Sending'],
            started:['Non confirmé','Unconfirmed'], accepted:['Transmis au relais','Submitted to relay'],
            uncertain:['À vérifier','Check delivery'], no_address:['Adresse absente ou invalide','Missing or invalid address'],
            disabled:['Notifications désactivées','Notifications off'], superseded:['Envoi abandonné','Superseded'],
            recent:['Renvoi récent · attendre une minute','Recently resent · wait a minute'],
            past:['Rendez-vous déjà commencé','Appointment already started'],
            stale:['Le rendez-vous ou l’envoi a changé. Actualisez avant de confirmer.','Booking or delivery changed. Refresh before confirming.'],
            conflict:['Vérifiez le lien Baïkal ou le conflit avant de confirmer.','Check the Baikal link or conflict first.'],
            busy:['Envoi ou annulation en cours','Delivery or cancellation in progress'],
            access:['Rendez-vous indisponible ou accès refusé','Booking unavailable or access denied'],
        };
        return mailText(...(labels[state] || ['Vérifiez le journal avant tout nouvel essai.','Check the mail log before retrying.']));
    }

    function setupConfirmation() {
        const button=document.getElementById('rdv-resend');
        const panel=document.getElementById('rdv-resend-panel');
        if (!button || !panel) return;
        const t=mailText, modal=$appointmentsModal[0], form=modal.querySelector('form');
        let baseline, serial=0, changed=false;
        const digest=()=>JSON.stringify(Array.from(form.querySelectorAll('input,textarea,select')).map(f=>[f.id,f.value,f.checked]));
        const put=(tag,value,cls='',parent=panel)=>{
            const element=document.createElement(tag);
            element.className=cls;
            element.textContent=value;
            parent.append(element);
            return element;
        };
        const targetName=role=>role==='customer'?t('Client','Customer'):t('Organisateur','Organizer');
        const show=message=>{
            panel.hidden=false;
            panel.replaceChildren();
            put('strong',message,'d-block mb-2');
            $appointmentsModal.find('.modal-body').scrollTop(0);
            panel.focus({preventScroll:true});
        };
        async function request(data) {
            const response=await fetch(App.Utils.Url.siteUrl('calendar/resend_confirmation'),{
                method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',
                headers:{'X-Requested-With':'XMLHttpRequest'},
                body:new URLSearchParams({csrf_token:vars('csrf_token'),appointment_id:$appointmentId.val(),...data})
            });
            const payload=await response.json();
            if (!response.ok || !payload.success) throw new Error(payload.error);
            return payload;
        }
        async function preview() {
            const seq=++serial;
            button.disabled=true;
            show(t('Lecture du rendez-vous enregistré…','Reading saved booking…'));
            try {
                const data=await request({action:'preview'});
                if(seq!==serial) return;
                show(t('Renvoyer la confirmation','Resend confirmation')+' · '+data.service);
                put('div',data.start+' – '+data.end.slice(11,16)+' · '+data.timezone,'mb-2');
                if(data.block) {put('p',deliveryLabel(data.block),'text-danger'); return;}
                if(data.pending) put('p',t('Une notification attend dans la file. Le renvoi remplace l’envoi en attente pour chaque destinataire choisi.','A notification is queued. A resend replaces queued mail for each selected recipient.'),'small mb-2');
                const choices=[];
                for (const role of ['customer','provider']) {
                    const status=data.targets[role];
                    const label=put('label','','d-flex gap-2 align-items-start border rounded p-2 mb-2 bg-white');
                    const box=put('input','','form-check-input flex-shrink-0',label);
                    box.type='checkbox'; box.value=role; box.disabled=status.eligibility!=='ready';
                    choices.push(box);
                    const description=put('span','','text-break',label);
                    put('b',targetName(role)+' · '+(status.email||'—'),'d-block',description);
                    const last=status.last?' · '+t('Dernière trace','Last record')+' '+status.last+' UTC':'';
                    const reason=box.disabled && status.eligibility!==status.state?' · '+deliveryLabel(status.eligibility):'';
                    put('small',deliveryLabel(status.state)+last+reason,'d-block',description);
                }
                const send=put('button',t('Envoyer la confirmation','Send confirmation'),'btn btn-primary');
                send.type='button'; send.id='rdv-resend-send'; send.disabled=true;
                for (const box of choices) box.onchange=()=>{send.disabled=!choices.some(c=>c.checked);};
                const dismiss=put('button',t('Fermer','Close'),'btn btn-light ms-2');
                dismiss.type='button'; dismiss.onclick=()=>{panel.hidden=true; button.focus();};
                send.onclick=async()=>{
                    if (seq!==serial || digest()!==baseline) {show(t('Enregistrez les modifications avant le renvoi.','Save changes before resending.')); return;}
                    const selected=choices.filter(c=>c.checked && !c.disabled);
                    if(!selected.length || send.disabled) return;
                    const audience=selected.length===2?'both':selected[0].value;
                    send.disabled=button.disabled=true;
                    choices.forEach(c=>{c.disabled=true;});
                    dismiss.disabled=true;
                    try {
                        const reply=await request({action:'send',audience,token:data.token});
                        if(seq!==serial) return;
                        show(t('Résultat du renvoi','Resend result'));
                        for (const [role,state] of Object.entries(reply.result)) {
                            put('div',targetName(role)+' · '+deliveryLabel(state),state==='accepted'?'text-success':'text-danger');
                        }
                        put('small',t('La réception finale dépend de la messagerie du destinataire.','Final delivery depends on the recipient’s mail service.'),'d-block mt-2');
                    } catch(error) {
                        if(seq===serial) show(deliveryLabel(error.message));
                    } finally {
                        if(seq===serial) button.disabled=false;
                    }
                };
            } catch(error) {
                if(seq===serial) show(deliveryLabel(error.message));
            } finally { if(seq===serial) button.disabled=false; }
        }
        $appointmentsModal.on('show.bs.modal',()=>{
            serial++; panel.hidden=true; panel.replaceChildren();
            button.hidden=!Number($appointmentId.val()); button.disabled=false; changed=false; baseline=digest();
        }).on('shown.bs.modal',()=>{ baseline=digest(); }).on('hidden.bs.modal',()=>{
            serial++; panel.hidden=true; panel.replaceChildren();
            if(changed) $reloadAppointments.trigger('click');
        });
        button.onclick=()=>{
            if(!Number($appointmentId.val())) return;
            if(digest()===baseline) {preview();return;}
            if(window.confirm(t('Enregistrer les modifications sans envoi automatique, puis choisir les destinataires de la confirmation ?',
                'Save changes without automatic mail, then choose recipients for the confirmation?'))) {
                const seq=++serial;
                const current=digest();
                $saveAppointment.triggerHandler('click',[()=>{
                    if(seq!==serial) return;
                    changed=true; baseline=current;
                    if(current===digest()) preview();
                    else show(t('D’autres modifications restent à enregistrer.','Additional changes remain unsaved.'));
                }]);
            }
        };
    }

    function addEventListeners() {
        const refreshMeeting = () => {
            const mode = vars('miro_modes')?.[$selectService.val()];
            const visible = ['choice','video'].includes(mode) && !$appointmentMeetingLink.val();
            $('#miro-request').prop('hidden', !visible);
            $('#miro-generate').prop('disabled',mode==='video').prop('checked',visible && mode==='video');
        };
        $appointmentsModal.on('show.bs.modal',refreshMeeting);
        $selectService.on('change',refreshMeeting);
        $appointmentMeetingLink.on('input',refreshMeeting);
        setupConfirmation();
        const $delete = $('#delete-appointment-in-modal');
        $appointmentsModal.on('show.bs.modal', () => {
            $delete.toggleClass('d-none', !Number($appointmentId.val()) || !vars('privileges')?.appointments?.delete);
        });
        $delete.on('click', () => cancelAppointment(Number($appointmentId.val()), () => {
            $appointmentsModal.modal('hide');
            $reloadAppointments.trigger('click');
            $selectFilterItem.trigger('caldav-conflicts-changed');
        }, $delete));
        /**
         * Event: Invalid Field "Input"
         *
         * Clear the invalid state as soon as the user corrects the field, instead of on the next save attempt.
         */
        $appointmentsModal.on('input change', '.is-invalid', (event) => {
            $(event.target).removeClass('is-invalid');
        });

        /**
         * Event: Manage Appointments Dialog Save Button "Click"
         *
         * Stores the appointment changes or inserts a new appointment depending on the dialog mode.
         */
        $saveAppointment.on('click', (event, afterSilentSave) => {
            // Before doing anything the appointment data need to be validated.
            if (!App.Components.AppointmentsModal.validateAppointmentForm()) {
                return;
            }

            // ID must exist on the object in order for the model to update the record and not to perform
            // an insert operation.

            const startDateTimeObject = App.Utils.UI.getDateTimePickerValue($startDatetime);
            const startDatetime = moment(startDateTimeObject).format('YYYY-MM-DD HH:mm:ss');

            const endDateTimeObject = App.Utils.UI.getDateTimePickerValue($endDatetime);
            const endDatetime = moment(endDateTimeObject).format('YYYY-MM-DD HH:mm:ss');

            const appointment = {
                id_services: $selectService.val(),
                id_users_provider: $selectProvider.val(),
                start_datetime: startDatetime,
                end_datetime: endDatetime,
                location: $appointmentLocation.val(),
                meeting_link: $appointmentMeetingLink.val(),
                request_miro: $('#miro-generate').prop('checked') ? '1' : '0',
                color: App.Components.ColorSelection.getColor($appointmentColor),
                status: $appointmentStatus.val(),
                notes: $appointmentNotes.val(),
                is_unavailability: Number(false),
            };

            if ($appointmentId.val() !== '') {
                // Set the id value, only if we are editing an appointment.
                appointment.id = $appointmentId.val();
            }

            const customer = {
                first_name: $firstName.val(),
                last_name: $lastName.val(),
                email: $email.val(),
                phone_number: $phoneNumber.val(),
                address: $address.val(),
                city: $city.val(),
                zip_code: $zipCode.val(),
                language: $language.val(),
                timezone: $timezone.val(),
                notes: $customerNotes.val(),
                custom_field_1: $customField1.val(),
                custom_field_2: $customField2.val(),
                custom_field_3: $customField3.val(),
                custom_field_4: $customField4.val(),
                custom_field_5: $customField5.val(),
            };

            if ($customerId.val() !== '') {
                // Set the id value, only if we are editing an appointment.
                customer.id = $customerId.val();
                appointment.id_users_customer = customer.id;
            }

            // Define success callback.
            const successCallback = (response) => {
                if (typeof afterSilentSave === 'function') {
                    if (response?.success) afterSilentSave();
                    else errorCallback();
                    return;
                }
                // Display success message to the user.
                App.Layouts.Backend.displayNotification(lang('appointment_saved'));

                // Close the modal dialog and refresh the calendar appointments.
                $appointmentsModal.find('.alert').addClass('d-none');
                $appointmentsModal.modal('hide');
                $reloadAppointments.trigger('click');
            };

            // Define error callback.
            const errorCallback = () => {
                $appointmentsModal.find('.modal-message').text(lang('service_communication_error'));
                $appointmentsModal.find('.modal-message').addClass('alert-danger').removeClass('d-none');
                $appointmentsModal.find('.modal-body').scrollTop(0);
            };

            // Check if this is an update (appointment has an ID)
            const isUpdate = Boolean(appointment.id);

            // Ask for the notification preference and save. The notification question comes last, so that the user
            // does not commit to it for an appointment that might never be created.
            const promptNotifyUsersAndSave = (forceSave) => {
                const save = (notifyUsers) => {
                    if (forceSave) {
                        App.Http.Calendar.saveAppointment(
                            appointment,
                            customer,
                            successCallback,
                            errorCallback,
                            notifyUsers,
                            true,
                        );

                        return;
                    }

                    // No conflict was reported, but another user might have booked the slot in the meanwhile.
                    App.Http.Calendar.saveAppointmentWithConflictHandling(
                        appointment,
                        customer,
                        successCallback,
                        errorCallback,
                        notifyUsers,
                    );
                };

                if (typeof afterSilentSave === 'function' && isUpdate) {
                    save(false);
                    return;
                }
                App.Utils.Message.show(
                    isUpdate ? lang('appointment_update') : lang('new_appointment_title'),
                    isUpdate ? lang('notify_users_on_update_question') : lang('notify_users_on_create_question'),
                    [
                        {
                            text: lang('no'),
                            click: (event, messageModal) => {
                                messageModal.hide();
                                save(false);
                            },
                        },
                        {
                            text: lang('yes'),
                            click: (event, messageModal) => {
                                messageModal.hide();
                                save(true);
                            },
                        },
                    ],
                );
            };

            // Prompt for a conflicting event first, so that the user does not answer the notification question for an
            // appointment that will not be created after all.
            const conflictCallback = (response) => {
                if (!response.conflict) {
                    promptNotifyUsersAndSave(false);

                    return;
                }

                App.Utils.Message.show(
                    lang('scheduling_conflict'),
                    response.message + ' ' + lang('would_you_like_to_proceed'),
                    [
                        {
                            text: lang('cancel'),
                            click: (event, messageModal) => {
                                messageModal.hide();
                            },
                        },
                        {
                            text: lang('proceed'),
                            click: (event, messageModal) => {
                                messageModal.hide();
                                promptNotifyUsersAndSave(true);
                            },
                        },
                    ],
                );
            };

            App.Http.Calendar.checkProviderConflict(appointment, conflictCallback, errorCallback);
        });

        /**
         * Event: Insert Appointment Button "Click"
         *
         * When the user presses this button, the manage appointment dialog opens and lets the user create a new
         * appointment.
         */
        $insertAppointment.on('click', () => {
            $('.popover').remove();

            App.Components.AppointmentsModal.resetModal();

            // Set the selected filter item and find the next appointment time as the default modal values.
            if ($selectFilterItem.find('option:selected').attr('type') === 'provider') {
                const providerId = $('#select-filter-item').val();

                const providers = vars('available_providers').filter(
                    (provider) => Number(provider.id) === Number(providerId),
                );

                if (providers.length) {
                    $selectService.val(providers[0].services[0]).trigger('change');
                    $selectProvider.val(providerId);
                }
            } else if ($selectFilterItem.find('option:selected').attr('type') === 'service') {
                $selectService.find('option[value="' + $selectFilterItem.val() + '"]').prop('selected', true);
            } else {
                $selectService.find('option:first').prop('selected', true).trigger('change');
            }

            $selectProvider.trigger('change');

            const serviceId = $selectService.val();

            const service = vars('available_services').find(
                (availableService) => Number(availableService.id) === Number(serviceId),
            );

            const duration = service ? service.duration : 60;

            const startMoment = moment();

            const currentMin = parseInt(startMoment.format('mm'));

            if (currentMin > 0 && currentMin < 15) {
                startMoment.set({minutes: 15});
            } else if (currentMin > 15 && currentMin < 30) {
                startMoment.set({minutes: 30});
            } else if (currentMin > 30 && currentMin < 45) {
                startMoment.set({minutes: 45});
            } else {
                startMoment.add(1, 'hour').set({minutes: 0});
            }

            App.Utils.UI.setDateTimePickerValue($startDatetime, startMoment.toDate());
            App.Utils.UI.setDateTimePickerValue($endDatetime, startMoment.add(duration, 'minutes').toDate());

            // Display modal form.
            $appointmentsModal.find('.modal-header h3').text(lang('new_appointment_title'));

            $appointmentsModal.modal('show');
        });

        /**
         * Event: Pick Existing Customer Button "Click"
         *
         * @param {jQuery.Event} event
         */
        $selectCustomer.on('click', (event) => {
            if (!$existingCustomersList.is(':visible')) {
                $(event.currentTarget).find('span').text(lang('hide'));
                $existingCustomersList.empty();
                $existingCustomersList.slideDown('slow');
                $filterExistingCustomers.fadeIn('slow').val('');
                vars('customers').forEach((customer) => {
                    $('<div/>', {
                        'data-id': customer.id,
                        'text':
                            (customer.first_name || '[No First Name]') + ' ' + (customer.last_name || '[No Last Name]'),
                    }).appendTo($existingCustomersList);
                });
            } else {
                $existingCustomersList.slideUp('slow');
                $filterExistingCustomers.fadeOut('slow');
                $(event.currentTarget).find('span').text(lang('select'));
            }
        });

        /**
         * Event: Select Existing Customer From List "Click"
         *
         * @param {jQuery.Event}
         */
        $appointmentsModal.on('click', '#existing-customers-list div', (event) => {
            const customerId = $(event.target).attr('data-id');

            const customer = vars('customers').find((customer) => Number(customer.id) === Number(customerId));

            if (customer) {
                $customerId.val(customer.id);
                $firstName.val(customer.first_name);
                $lastName.val(customer.last_name);
                $email.val(customer.email);
                $phoneNumber.val(customer.phone_number);
                $address.val(customer.address);
                $city.val(customer.city);
                $zipCode.val(customer.zip_code);
                $language.val(customer.language);
                $timezone.val(customer.timezone);
                $customerNotes.val(customer.notes);
                $customField1.val(customer.custom_field_1);
                $customField2.val(customer.custom_field_2);
                $customField3.val(customer.custom_field_3);
                $customField4.val(customer.custom_field_4);
                $customField5.val(customer.custom_field_5);
            }

            $selectCustomer.trigger('click'); // Hide the list.
        });

        let filterExistingCustomersTimeout = null;

        /**
         * Event: Filter Existing Customers "Change"
         *
         * @param {jQuery.Event}
         */
        $filterExistingCustomers.on('keyup', (event) => {
            if (filterExistingCustomersTimeout) {
                clearTimeout(filterExistingCustomersTimeout);
            }

            const keyword = $(event.target).val().toLowerCase();

            filterExistingCustomersTimeout = setTimeout(() => {
                $('#loading').css('visibility', 'hidden');

                App.Http.Customers.search(keyword, 50)
                    .done((response) => {
                        $existingCustomersList.empty();

                        response.forEach((customer) => {
                            $('<div/>', {
                                'data-id': customer.id,
                                'text':
                                    (customer.first_name || '[No First Name]') +
                                    ' ' +
                                    (customer.last_name || '[No Last Name]'),
                            }).appendTo($existingCustomersList);

                            // Verify if this customer is on the old customer list.
                            const result = vars('customers').filter((existingCustomer) => {
                                return Number(existingCustomer.id) === Number(customer.id);
                            });

                            // Add it to the customer list.
                            if (!result.length) {
                                vars('customers').push(customer);
                            }
                        });
                    })
                    .fail(() => {
                        // If there is any error on the request, search by the local client database.
                        $existingCustomersList.empty();

                        vars('customers').forEach((customer) => {
                            if (
                                customer.first_name.toLowerCase().indexOf(keyword) !== -1 ||
                                customer.last_name.toLowerCase().indexOf(keyword) !== -1 ||
                                customer.email.toLowerCase().indexOf(keyword) !== -1 ||
                                customer.phone_number.toLowerCase().indexOf(keyword) !== -1 ||
                                customer.address.toLowerCase().indexOf(keyword) !== -1 ||
                                customer.city.toLowerCase().indexOf(keyword) !== -1 ||
                                customer.zip_code.toLowerCase().indexOf(keyword) !== -1 ||
                                customer.notes.toLowerCase().indexOf(keyword) !== -1
                            ) {
                                $('<div/>', {
                                    'data-id': customer.id,
                                    'text':
                                        (customer.first_name || '[No First Name]') +
                                        ' ' +
                                        (customer.last_name || '[No Last Name]'),
                                }).appendTo($existingCustomersList);
                            }
                        });
                    })
                    .always(() => {
                        $('#loading').css('visibility', '');
                    });
            }, 1000);
        });

        /**
         * Event: Selected Service "Change"
         *
         * When the user clicks on a service, its available providers should become visible. We also need to
         * update the start and end time of the appointment.
         */
        $selectService.on('change', () => {
            const serviceId = $selectService.val();

            const providerId = $selectProvider.val();

            $selectProvider.empty();

            // Automatically update the service duration.
            const service = vars('available_services').find((availableService) => {
                return Number(availableService.id) === Number(serviceId);
            });

            if (service?.color) {
                App.Components.ColorSelection.setColor($appointmentColor, service.color);
            }

            const duration = service ? service.duration : 60;

            const startDateTimeObject = App.Utils.UI.getDateTimePickerValue($startDatetime);
            const endDateTimeObject = new Date(startDateTimeObject.getTime() + duration * 60000);
            App.Utils.UI.setDateTimePickerValue($endDatetime, endDateTimeObject);

            // Update the providers select box.

            vars('available_providers').forEach((provider) => {
                provider.services.forEach((providerServiceId) => {
                    if (
                        vars('role_slug') === App.Layouts.Backend.DB_SLUG_PROVIDER &&
                        Number(provider.id) !== vars('user_id')
                    ) {
                        return; // continue
                    }

                    if (
                        vars('role_slug') === App.Layouts.Backend.DB_SLUG_SECRETARY &&
                        vars('secretary_providers').indexOf(Number(provider.id)) === -1
                    ) {
                        return; // continue
                    }

                    // If the current provider is able to provide the selected service, add him to the list box.
                    if (Number(providerServiceId) === Number(serviceId)) {
                        $selectProvider.append(new Option(provider.first_name + ' ' + provider.last_name, provider.id));
                    }
                });

                if ($selectProvider.find(`option[value="${providerId}"]`).length) {
                    $selectProvider.val(providerId);
                }
            });
        });

        /**
         * Event: Provider "Change"
         */
        $selectProvider.on('change', () => {
            updateTimezone();
        });

        /**
         * Event: Enter New Customer Button "Click"
         */
        $newCustomer.on('click', () => {
            $customerId.val('');
            $firstName.val('');
            $lastName.val('');
            $email.val('');
            $phoneNumber.val('');
            $address.val('');
            $city.val('');
            $zipCode.val('');
            $language.val(vars('default_language'));
            $timezone.val(vars('default_timezone'));
            $customerNotes.val('');
            $customField1.val('');
            $customField2.val('');
            $customField3.val('');
            $customField4.val('');
            $customField5.val('');
        });
    }

    /**
     * Reset Appointment Dialog
     *
     * This method resets the manage appointment dialog modal to its initial state. After that you can make
     * any modification might be necessary in order to bring the dialog to the desired state.
     */
    function resetModal() {
        // Empty form fields.
        $appointmentsModal.find('input, textarea').val('');
        $appointmentsModal.find('.modal-message').addClass('.d-none');
        $appointmentsModal.find('.is-invalid').removeClass('is-invalid');

        const defaultStatusValue = $appointmentStatus.find('option:first').val();
        $appointmentStatus.val(defaultStatusValue);

        $language.val(vars('default_language'));
        $timezone.val(vars('default_timezone'));

        // Reset color.
        $appointmentColor.find('.color-selection-option:first').trigger('click');

        // Prepare service and provider select boxes.
        $selectService.val($selectService.eq(0).attr('value'));

        // Fill the providers list box with providers that can serve the appointment's service and then select the
        // user's provider.
        $selectProvider.empty();
        vars('available_providers').forEach((provider) => {
            const serviceId = $selectService.val();

            const canProvideService =
                provider.services.filter((providerServiceId) => {
                    return Number(providerServiceId) === Number(serviceId);
                }).length > 0;

            if (canProvideService) {
                // Add the provider to the list box.
                $selectProvider.append(new Option(provider.first_name + ' ' + provider.last_name, provider.id));
            }
        });

        // Close existing customers-filter frame.
        $existingCustomersList.slideUp('slow');
        $filterExistingCustomers.fadeOut('slow');
        $selectCustomer.find('span').text(lang('select'));

        // Setup start and datetimepickers.
        // Get the selected service duration. It will be needed in order to calculate the appointment end datetime.
        const serviceId = $selectService.val();

        const service = vars('available_services').forEach((service) => Number(service.id) === Number(serviceId));

        const duration = service ? service.duration : 0;

        const startDatetime = new Date();
        const endDatetime = moment().add(duration, 'minutes').toDate();

        App.Utils.UI.initializeDateTimePicker($startDatetime, {
            onClose: () => {
                const serviceId = $selectService.val();

                // Automatically update the #end-datetime DateTimePicker based on service duration.
                const service = vars('available_services').find(
                    (availableService) => Number(availableService.id) === Number(serviceId),
                );

                const startDateTimeObject = App.Utils.UI.getDateTimePickerValue($startDatetime);
                const endDateTimeObject = new Date(startDateTimeObject.getTime() + service.duration * 60000);
                App.Utils.UI.setDateTimePickerValue($endDatetime, endDateTimeObject);
            },
        });

        App.Utils.UI.setDateTimePickerValue($startDatetime, startDatetime);

        App.Utils.UI.initializeDateTimePicker($endDatetime);
        App.Utils.UI.setDateTimePickerValue($endDatetime, endDatetime);
        $appointmentsModal.find('.modal-message').removeClass('alert-danger').text('').addClass('d-none');
    }

    /**
     * Validate the manage appointment dialog data.
     *
     * Validation checks need to run every time the data are going to be saved.
     *
     * @return {Boolean} Returns the validation result.
     */
    function validateAppointmentForm() {
        // Reset previous validation css formatting.
        $appointmentsModal.find('.is-invalid').removeClass('is-invalid');
        $appointmentsModal.find('.modal-message').addClass('d-none');

        try {
            // Check required fields.
            let missingRequiredField = false;

            $appointmentsModal.find('.required').each((index, requiredField) => {
                if ($(requiredField).val() === '' || $(requiredField).val() === null) {
                    $(requiredField).addClass('is-invalid');
                    missingRequiredField = true;
                }
            });

            if (missingRequiredField) {
                throw new Error(lang('fields_are_required'));
            }

            // Check email address.
            if (
                $appointmentsModal.find('#email').val() &&
                !App.Utils.Validation.email($appointmentsModal.find('#email').val())
            ) {
                $appointmentsModal.find('#email').addClass('is-invalid');
                throw new Error(lang('invalid_email'));
            }

            // Check phone number.
            if (
                $appointmentsModal.find('#phone-number').val() &&
                !App.Utils.Validation.phone($appointmentsModal.find('#phone-number').val())
            ) {
                $appointmentsModal.find('#phone-number').addClass('is-invalid');
                throw new Error(lang('invalid_phone'));
            }

            // Check appointment start and end time.
            const startDateTimeObject = App.Utils.UI.getDateTimePickerValue($startDatetime);
            const endDateTimeObject = App.Utils.UI.getDateTimePickerValue($endDatetime);

            if (startDateTimeObject > endDateTimeObject) {
                $startDatetime.addClass('is-invalid');
                $endDatetime.addClass('is-invalid');
                throw new Error(lang('start_date_before_end_error'));
            }

            return true;
        } catch (error) {
            $appointmentsModal
                .find('.modal-message')
                .addClass('alert-danger')
                .text(error.message)
                .removeClass('d-none');

            // The message is rendered on top of the modal, while the save button is at the bottom of it.
            $appointmentsModal.find('.modal-body').scrollTop(0);

            return false;
        }
    }

    /**
     * Initialize the module.
     */
    function initialize() {
        addEventListeners();
    }

    document.addEventListener('DOMContentLoaded', initialize);

    return {
        resetModal,
        validateAppointmentForm,
        cancelAppointment,
        deliveryLabel,
    };
})();
